<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\DailyReport;
use App\Models\ExtraMaterial;
use App\Models\LogEntry;
use App\Models\MaterialRequest;
use App\Models\MaterialRequestLine;
use App\Models\PurchaseOrder;
use App\Models\Receipt;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Support\Report\Reporting;
use App\Support\Role;
use App\Support\Supply\Purchasing;
use App\Support\Supply\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Tests\BuildsProject;
use Tests\TestCase;

/** The page is older than the data: the "Back" button, a second press, a colleague who was faster. */
class OldPageTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildProject();
    }

    public function test_order_sent_again_after_going_back_is_not_called_placed(): void
    {
        $line = $this->decided($this->line('14', '100'), '100');
        $url = route('orders.store', $this->project->id);
        $form = $this->orderForm([[$line, '60', '10']], ['action' => 'draft']);
        $this->switchTo('buyer')->post($url, $form)->assertSessionHasNoErrors();
        $again = $this->orderForm([[$line, '100', '10']], ['form_key' => $form['form_key']]);
        $this->followingRedirects()->post($url, $again)->assertSee('artıq qaralama kimi saxlanılıb, təkrar yazılmadı')->assertDontSee('Təchizatçıya sifariş verildi.')->assertSee('value="60"', false);
        $order = PurchaseOrder::sole();
        $this->assertSame(['draft', '60.0000'], [$order->status, $order->lines()->sole()->quantity]);

        // The same for an order that was placed at once.
        $order->delete();
        $this->post($url, $again)->assertSessionHas('success', 'Təchizatçıya sifariş verildi.');
        $this->post($url, $form)->assertSessionHas('warning', 'Bu sifariş artıq verilib, təkrar yazılmadı.');
        $this->assertSame(['ordered', '100.0000'], [PurchaseOrder::sole()->status, PurchaseOrder::sole()->lines()->sole()->quantity]);
    }

    public function test_second_press_on_placing_a_draft_blames_nobody(): void
    {
        $line = $this->decided($this->line('14', '100'), '10');
        $order = $this->buy([[$line, '10', '1']], ['action' => 'draft']);
        [$page, $update] = [route('orders.show', $order->id), route('orders.update', $order->id)];
        $form = $this->orderForm([[$line, '10', '1']], ['version' => $this->versionOf($page)]);
        $this->from($page)->put($update, $form)->assertSessionHas('success');
        $this->from($page)->followingRedirects()->put($update, $form)->assertSee(PurchaseOrder::FIXED)->assertDontSee('başqa əməkdaş');

        // Both presses are on their way at once.
        $order = $this->buy([[$this->decided($this->line('15', '100'), '10'), '10', '1']], ['action' => 'draft']);
        $version = $this->versionOf(route('orders.show', $order->id));
        $form = $this->orderForm([[$order->lines->sole()->requestLine, '10', '1']], ['version' => $version]);
        $this->meanwhile(fn () => app(Purchasing::class)->saveOrder($this->project, PurchaseOrder::find($order->id), $this->people['buyer'], ['supplier_id' => $this->supplier->id], [$order->lines->sole()->request_line_id => ['quantity' => '10', 'price' => '1', 'excess_reason' => null]], true));
        $this->put(route('orders.update', $order->id), $form)->assertSessionHasErrors(['project' => PurchaseOrder::FIXED]);
    }

    public function test_draft_order_saved_by_two_people_at_once(): void
    {
        $line = $this->decided($this->line('14', '500'), '100');
        $order = $this->buy([[$line, '60', '10']], ['action' => 'draft']);
        $form = $this->orderForm([[$line, '70', '12']], ['version' => $this->versionOf(route('orders.show', $order->id)), 'action' => 'draft']);
        $this->meanwhile(fn () => app(Purchasing::class)->saveOrder($this->project, PurchaseOrder::find($order->id), $this->people['director'], ['supplier_id' => $this->supplier->id], [$line->id => ['quantity' => '100', 'price' => '9', 'excess_reason' => null]], false));
        $this->put(route('orders.update', $order->id), $form)->assertSessionHasErrors('project');
        $this->assertNotSame('70.0000', $order->lines()->sole()->quantity);
    }

    public function test_decision_of_a_colleague_is_not_overwritten(): void
    {
        $item = $this->line('14', '500');
        $this->bring($item, '40');
        $line = $this->ask($item, '100');
        $this->decide($line, '40')->assertSessionHasNoErrors();
        $this->switchTo('director')->from(route('purchases'))->followingRedirects()->post(route('purchases.decide', $line->id), ['stock' => '0'])->assertSee('B01-014: bu material üzrə qərar artıq verilib, anbardan 40 m².');
        $this->assertSame('40.0000', $line->fresh()->stock_quantity);
        // A second press of the same decision is no news.
        $this->decide($line, '40')->assertSessionHasNoErrors();
        $this->post(route('purchases.decide', $line->id), ['undo' => 1])->assertSessionHasNoErrors();
        $this->decide($line, '0')->assertSessionHasNoErrors();
        $this->assertSame('0.0000', $line->fresh()->stock_quantity);
    }

    /** The form or the line that the refusal belongs to is not on the page any more. */
    public function test_refusal_is_shown_even_when_its_form_is_gone(): void
    {
        [$first, $second] = [$this->ask($this->line('14', '500'), '100'), $this->decided($this->line('15', '500'), '20')];
        $this->switchTo('foreman')->post(route('requests.cancel', $first->request_id), ['reason' => 'Lazım deyil'])->assertSessionHasNoErrors();
        $this->switchTo('buyer')->from(route('purchases'))->followingRedirects()->post(route('purchases.decide', $first->id), ['stock' => '0'])->assertSee('B01-014: bu sətir artıq bağlanıb.');

        // One line of the order form is closed, then the other one too, and the form itself disappears.
        $third = $this->decided($this->line('16', '500'), '10');
        [$page, $store] = [route('orders.create', $this->project->id), route('orders.store', $this->project->id)];
        $form = $this->orderForm([[$second, '20', '2'], [$third, '10', '1']]);
        foreach ([$second, $third] as $line) {
            $this->switchTo('foreman')->post(route('requests.cancel', $line->request_id), ['reason' => 'Lazım deyil'])->assertSessionHasNoErrors();
            $this->switchTo('buyer')->from($page)->followingRedirects()->post($store, $form)->assertSee('Seçdiyiniz materiallardan biri artıq bağlanıb');
        }

        $order = $this->ordered($this->line('17', '100'), '100');
        $this->receive($order, '100');
        $this->switchTo('buyer')->from(route('orders.show', $order->id))->followingRedirects()->post(route('orders.cancel', $order->id), ['reason' => 'x'])->assertSee('Bu sifariş artıq bağlanıb.');
        $request = $order->lines->sole()->requestLine->request_id;
        $this->switchTo('foreman')->from(route('requests.show', $request))->followingRedirects()->post(route('requests.cancel', $request), ['reason' => 'x'])->assertSee('Bunu artıq ləğv etmək olmur');
    }

    public function test_request_sent_or_cancelled_in_another_window(): void
    {
        $item = $this->line('14', '100');
        $line = $this->ask($item, '10');
        $page = route('requests.line', [$line->request_id, 'movqe' => $item->ref()]);
        $this->from($page)->followingRedirects()->post(route('requests.line', $line->request_id), $this->requestForm($item, '5'))->assertSee('Bu sifariş artıq göndərilib. Yeni sifariş yaradın.');
        $this->post(route('requests.cancel', $line->request_id), ['reason' => 'Lazım deyil'])->assertSessionHasNoErrors();
        $this->post(route('requests.send', $line->request_id))->assertSessionHas('warning', 'Bu sifariş artıq ləğv edilib.')->assertSessionMissing('success');
        $this->assertSame(1, $line->request->lines()->count());
    }

    /** Going back is the only way to correct the waybill, so what was typed last counts. */
    public function test_waybill_corrected_after_going_back(): void
    {
        $other = Supplier::create(['name' => 'Beton MMC']);
        $url = route('receipts.create', $this->project->id);
        $form = ['source' => 'company', 'supplier_id' => $this->supplier->id, 'received_on' => today()->format('Y-m-d'), 'waybill_number' => 'Q-1', 'form_key' => $this->key()];
        $this->switchTo('storekeeper')->post($url, $form)->assertSessionHasNoErrors();
        $fixed = [...$form, 'supplier_id' => $other->id, 'waybill_number' => 'Q-2', 'received_on' => today()->subDay()->format('Y-m-d')];
        foreach (range(1, 2) as $press) {
            $this->post($url, [...$fixed, 'photo' => $this->picture()])->assertSessionHasNoErrors()->assertSessionMissing('warning');
        }
        $receipt = Receipt::sole();
        $this->assertSame([$other->id, 'Q-2', $fixed['received_on'], 1], [$receipt->supplier_id, $receipt->waybill_number, $receipt->received_on->format('Y-m-d'), $receipt->attachments()->count()]);

        // A posted receipt stays as it is, and the page says so.
        $this->post(route('receipts.line', $receipt->id), ['movqe' => $this->line('14', '100')->ref(), 'quantity' => '10', 'form_key' => $this->key()])->assertSessionHasNoErrors();
        $this->postReceipt($receipt, ['10'])->assertSessionHasNoErrors();
        $this->post($url, $form)->assertSessionHas('warning', Receipt::FIXED);
        $this->assertSame([$other->id, 'Q-2'], [$receipt->fresh()->supplier_id, $receipt->fresh()->waybill_number]);
    }

    public function test_receipt_sent_again_with_other_quantities_is_not_called_saved(): void
    {
        $item = $this->line('14', '100');
        $receipt = $this->startReceipt(null);
        $form = ['movqe' => $item->ref(), 'quantity' => '10', 'form_key' => $this->key()];
        $this->post(route('receipts.line', $receipt->id), $form)->assertSessionHas('success');
        $this->post(route('receipts.line', $receipt->id), [...$form, 'quantity' => '20'])->assertSessionHas('warning')->assertSessionMissing('success');
        $this->assertSame('10.0000', $receipt->lines()->sole()->quantity);
        $this->postReceipt($receipt, ['60'])->assertSessionHas('success');
        $this->postReceipt($receipt, ['50'])->assertSessionHas('warning')->assertSessionMissing('success');
        $this->assertNumbers(['60'], [$this->stock($item)->onHand()]);
        $this->from(route('receipts.line', [$receipt->id, 'movqe' => $item->ref()]))->followingRedirects()->post(route('receipts.line', $receipt->id), [...$form, 'form_key' => $this->key()])->assertSee(Receipt::FIXED);
    }

    public function test_receipt_for_an_order_closed_meanwhile(): void
    {
        $order = $this->ordered($this->line('14', '100'), '100');
        $draft = $this->buy([[$this->decided($this->line('15', '100'), '10'), '10', '1']], ['action' => 'draft']);
        $form = ['source' => 'company', 'order_id' => $order->id, 'received_on' => today()->format('Y-m-d'), 'form_key' => $this->key()];
        $this->post(route('orders.cancel', $order->id), ['reason' => 'Gecikir'])->assertSessionHasNoErrors();
        $this->switchTo('storekeeper')->followingRedirects()->post(route('receipts.create', $this->project->id), $form)->assertOk()->assertSee('Sifariş № 1 artıq bağlanıb.')->assertSee('Sifarişsiz material');
        // A draft of the buyer does not exist for the store.
        $this->post(route('receipts.create', $this->project->id), [...$form, 'order_id' => $draft->id])->assertNotFound();
        $this->assertSame(0, Receipt::count());
    }

    /** The order is read again after the wait, both ways round. */
    public function test_receipt_is_cancelled_while_something_happens_to_its_order(): void
    {
        $order = $this->ordered($this->line('14', '100'), '100');
        $receipt = $this->receive($order, '60');
        $this->meanwhile(fn () => app(Purchasing::class)->cancelOrder(PurchaseOrder::find($order->id), 'Gecikir'));
        $this->post(route('receipts.cancel', $receipt->id), ['reason' => 'Səhv qaimə'])->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $order->fresh()->status);

        $item = $this->line('15', '100');
        $order = $this->ordered($item, '100');
        [$first, $second] = [$this->receive($order, '60'), $this->startReceipt($order)];
        $this->meanwhile(fn () => app(Warehouse::class)->post(Receipt::find($second->id), $this->people['storekeeper'], [], false));
        $this->post(route('receipts.cancel', $first->id), ['reason' => 'Səhv qaimə'])->assertSessionHasNoErrors();
        $this->assertNumbers(['40', '60'], [$this->need($item)->onHand, $this->need($item)->onWay]);
        $this->assertSame('partial', $order->fresh()->status);
    }

    public function test_second_press_makes_no_second_supplier(): void
    {
        $this->assertSame(1, preg_match('/name="form_key" value="([^"]+)"/', $this->switchTo('buyer')->get(route('suppliers.create'))->getContent(), $key));
        $form = ['name' => 'Beton MMC', 'form_key' => $key[1]];
        $this->post(route('suppliers.store'), $form)->assertSessionHas('success');
        $made = Supplier::where('name', 'Beton MMC')->sole();
        $this->post(route('suppliers.store'), [...$form, 'phone' => '050'])->assertRedirect(route('suppliers.show', $made->id))->assertSessionHas('warning');
        $this->assertSame([2, null], [Supplier::count(), $made->fresh()->phone]);
        $this->post(route('suppliers.store'), ['name' => 'Beton MMC'])->assertSessionHasErrors('form_key');
    }

    /** What the browser sends from the card of this person as it looks now. */
    private function staffCard(string $who, User $person): array
    {
        $page = $this->switchTo($who)->get(route('users.edit', $person))->assertOk()->getContent();
        preg_match_all('/<input type="hidden" name="(had\w*)" value="([^"]*)">/', $page, $hidden);
        preg_match_all('/<input type="checkbox" name="(\w+)" value="1" checked>/', $page, $ticks);
        preg_match_all('/name="roles\[\]" value="(\w+)" checked>/', $page, $roles);
        preg_match_all('/name="projects\[\]" value="(\d+)" checked>/', $page, $projects);

        return ['full_name' => $person->full_name, 'username' => $person->username, ...array_combine($hidden[1], $hidden[2]), ...array_fill_keys($ticks[1], '1'), 'roles' => $roles[1], 'projects' => $projects[1]];
    }

    /** @return array{list<string>, bool, bool, bool} the roles, whether the account is on, and the two rights */
    private function rightsOf(User $person): array
    {
        $person = User::find($person->id);

        return [$person->roles->pluck('role')->sort()->values()->all(), $person->is_active, $person->can_view_costs, $person->can_use_assistant];
    }

    /** Open since the morning. The director has dismissed this person meanwhile, and here somebody only writes down a telephone number. */
    public function test_an_old_staff_card_gives_back_neither_the_access_nor_a_right(): void
    {
        $this->people['rena'] = $this->person('rena', [Role::Director]);
        $person = $this->people['foreman'];
        $person->setRoles(['foreman', 'finance']);
        $person->forceFill(['can_view_costs' => true, 'can_use_assistant' => true])->save();
        $save = fn (string $who, array $card) => $this->switchTo($who)->put(route('users.update', $person), $card)->assertSessionHasNoErrors()->assertRedirect(route('users'));
        $old = $this->staffCard('rena', $person);
        $save('rena', $old);
        $this->assertSame([['finance', 'foreman'], true, true, true], $this->rightsOf($person));

        $save('director', ['roles' => ['foreman'], ...Arr::except($old, ['roles', 'is_active', 'can_view_costs', 'can_use_assistant'])]);
        $save('rena', [...$old, 'phone' => '+994 50 123 45 67']);
        $this->assertSame([['foreman'], false, false, false], $this->rightsOf($person));
        $this->assertSame('+994 50 123 45 67', $person->fresh()->phone);
        // What is ticked or cleared on the old page itself counts, and nothing else.
        $save('rena', [...$old, 'roles' => ['finance', 'buyer']]);
        $this->assertSame([['buyer'], false, false, false], $this->rightsOf($person));

        // The colleague is faster by a moment: both pages were opened before.
        $old = $this->staffCard('rena', $person);
        $this->meanwhile(fn () => User::whereKey($person->id)->update(['can_use_assistant' => true]), 'update "users" set "is_active" = is_active');
        $save('rena', [...$old, 'is_active' => '1']);
        $this->assertSame([['buyer'], true, false, true], $this->rightsOf($person));
        // The administrator is not told of a right that is not theirs to give, and does not take it away.
        $old = $this->staffCard('admin', $person);
        $this->get(route('users.edit', $person))->assertDontSee('can_use_assistant');
        $save('admin', Arr::except($old, 'is_active'));
        $this->assertSame([['buyer'], false, false, true], $this->rightsOf($person));
    }

    public function test_what_two_people_have_done_to_a_staff_card_is_checked_together(): void
    {
        $person = $this->people['foreman'];
        $person->setRoles(['foreman', 'buyer']);
        $url = route('users.update', $person);
        $old = $this->staffCard('admin', $person);
        $this->switchTo('director')->put($url, [...$old, 'roles' => ['buyer']])->assertSessionHasNoErrors();
        // Each of the two has left one role, and together they would leave none.
        $this->switchTo('admin')->put($url, [...$old, 'roles' => ['foreman']])->assertSessionHasErrors(['roles' => 'Siz yazarkən başqa əməkdaş rolları dəyişib. Səhifəni yeniləyin və rolları yenidən seçin.']);
        $this->assertSame(['buyer'], $this->rightsOf($person)[0]);
        // A wrong name must not make the form forget what stood there at first.
        $this->from(route('users.edit', $person))->followingRedirects()->put($url, [...$old, 'full_name' => ''])->assertOk()->assertSee('name="had_ticks" value="'.$old['had_ticks'].'"', false);

        // The only director stays, whichever page it is.
        $own = $this->staffCard('director', $this->people['director']);
        foreach ([Arr::except($own, 'is_active'), [...$own, 'roles' => ['foreman']]] as $card) {
            $this->put(route('users.update', $this->people['director']), $card)->assertSessionHasErrors(['roles' => 'Sistemdə ən azı bir aktiv şirkət rəhbəri qalmalıdır.']);
        }
        $this->assertSame([['director'], true], array_slice($this->rightsOf($this->people['director']), 0, 2));
    }

    public function test_second_press_makes_no_second_customer(): void
    {
        $this->assertSame(1, preg_match('/name="form_key" value="([^"]+)"/', $this->switchTo('manager')->get(route('customers.create'))->getContent(), $key));
        $form = ['name' => 'Beton İnşaat MMC', 'sector' => 'private', 'form_key' => $key[1]];
        $this->post(route('customers.store'), $form)->assertRedirect(route('customers'))->assertSessionHas('success');
        $made = Customer::where('name', 'Beton İnşaat MMC')->sole();
        $this->post(route('customers.store'), [...$form, 'phone' => '050'])->assertRedirect(route('customers.edit', $made))->assertSessionHas('warning', 'Bu sifarişçi artıq saxlanılıb, təkrar yazılmadı. Məlumatları bu səhifədə dəyişmək olar.')->assertSessionMissing('success');
        $this->assertSame([2, null, 1], [Customer::count(), $made->fresh()->phone, LogEntry::where('text', 'Sifarişçi saxlanıldı: Beton İnşaat MMC')->count()]);
        // From a page of its own it is another customer, whatever the name.
        $this->post(route('customers.store'), [...$form, 'form_key' => $this->key()])->assertSessionHas('success');
        $this->assertSame(3, Customer::count());
        $this->post(route('customers.store'), [...$form, 'form_key' => 'x'])->assertSessionHasErrors('form_key');
    }

    /** The director writes the tax number while the manager has the card open and adds the person to call. */
    public function test_an_old_customer_card_does_not_overwrite_a_colleague(): void
    {
        $customer = Customer::sole();
        [$edit, $update, $card] = [route('customers.edit', $customer), route('customers.update', $customer), ['name' => $customer->name, 'sector' => 'private']];
        $old = $this->switchTo('manager')->versionOf($edit);
        $this->switchTo('director')->put($update, [...$card, 'voen' => '1234567890', 'phone' => '050 111 22 33', 'version' => $old])->assertSessionHasNoErrors()->assertRedirect(route('customers'));
        $this->put($update, [...$card, 'contact' => 'Rauf Quliyev'])->assertSessionHasErrors('project');
        $this->assertSame(['1234567890', '050 111 22 33', null], [$customer->refresh()->voen, $customer->phone, $customer->contact]);
        // What the form does not show is no reason to refuse.
        $version = $this->versionOf($edit);
        $customer->forceFill(['updated_at' => now()->addDay()])->save();
        $this->put($update, [...$card, 'voen' => '1234567890', 'phone' => '050 111 22 33', 'contact' => 'Rauf Quliyev', 'version' => $version])->assertSessionHasNoErrors()->assertRedirect(route('customers'));
        $this->assertSame(['1234567890', 'Rauf Quliyev'], [$customer->refresh()->voen, $customer->contact]);
    }

    /** Both have seen the same card and press at the same moment. */
    public function test_two_people_save_one_card_at_once(): void
    {
        foreach ([[Customer::sole(), 'customers', 'manager'], [Supplier::sole(), 'suppliers', 'buyer']] as [$card, $table, $who]) {
            $form = [...$card->only(['name', 'sector']), 'version' => $this->switchTo($who)->versionOf(route("{$table}.edit", $card->id))];
            $this->meanwhile(fn () => $card->newQuery()->whereKey($card->id)->update(['phone' => '050 111 22 33']), "update \"{$table}\" set \"name\" = name");
            $this->put(route("{$table}.update", $card->id), [...$form, 'contact' => 'Rauf Quliyev'])->assertSessionHasErrors('project');
            $this->assertNull($card->refresh()->contact);
        }
    }

    public function test_second_press_on_delete_is_not_a_missing_page(): void
    {
        $item = $this->line('14', '100');
        $line = $this->ask($item, '10', send: false);
        $receipt = $this->startReceipt(null);
        $this->post(route('receipts.line', $receipt->id), ['movqe' => $item->ref(), 'quantity' => '10', 'form_key' => $this->key()])->assertSessionHasNoErrors();
        $extra = $receipt->lines()->sole()->id;
        foreach (range(1, 2) as $press) {
            $this->switchTo('foreman')->delete(route('requests.remove', [$line->request_id, $line->id]))->assertRedirect(route('requests.show', $line->request_id))->assertSessionHas('success');
            $this->switchTo('storekeeper')->post(route('receipts.save', $receipt->id), ['action' => "remove-{$extra}"])->assertRedirect(route('receipts.show', $receipt->id));
        }
        foreach (range(1, 2) as $press) {
            $this->delete(route('receipts.drop', [$this->project->id, $receipt->id]))->assertRedirect(route('stock', $this->project->id))->assertSessionHas('success');
        }
        $this->assertSame([0, 0], [Receipt::count(), $line->request->lines()->count()]);
    }

    /** Two windows of one person: the draft goes away in one of them while the other is still writing in it. */
    public function test_draft_that_has_just_been_thrown_away_is_a_missing_page(): void
    {
        [$item, $other] = [$this->line('14', '100'), $this->line('15', '100')];
        $away = function (MaterialRequestLine $line): void {
            $this->meanwhile(fn () => MaterialRequest::whereKey($line->request_id)->delete());
        };
        $line = $this->ask($item, '10', send: false);
        $away($line);
        $this->post(route('requests.line', $line->request_id), $this->requestForm($other, '5'))->assertNotFound();
        $line = $this->ask($item, '10', send: false);
        $away($line);
        $this->delete(route('requests.remove', [$line->request_id, $line->id]))->assertNotFound();
        $line = $this->ask($item, '10', send: false);
        $away($line);
        $this->delete(route('requests.drop', [$this->project->id, $line->request_id]))->assertRedirect(route('requests', $this->project->id))->assertSessionHas('success');
        $this->assertModelMissing($line);
    }

    public function test_same_file_is_not_kept_twice(): void
    {
        $receipt = $this->startReceipt(null);
        $content = $this->picture()->getContent();
        foreach (['qaimə.jpg', 'qaimə.jpg', 'arxa.jpg'] as $name) {
            $this->post(route('receipts.attach', $receipt->id), ['photo' => $this->upload($name, $content)])->assertSessionHasNoErrors();
        }
        $this->assertSame(['qaimə.jpg', 'arxa.jpg'], $receipt->attachments()->pluck('original_name')->all());
        $this->assertSame(2, LogEntry::where('text', 'like', '%fayl əlavə edildi')->count());
    }

    /** What did not arrive or was cancelled is not checked by the estimator. */
    public function test_material_outside_the_estimate_leaves_nothing_behind(): void
    {
        $item = $this->line('14', '100');
        $new = ['esas' => 'yox', 'name' => 'Bolt', 'unit' => 'ədəd', 'site_id' => $item->site_id, 'extra_reason' => 'x', 'quantity' => '5', 'needed_on' => today()->format('Y-m-d')];
        $receipt = $this->startReceipt(null);
        $url = route('receipts.line', $receipt->id);
        $this->post($url, ['movqe' => $item->ref(), 'quantity' => '10', 'form_key' => $this->key()])->assertSessionHasNoErrors();
        $this->post($url, [...$new, 'form_key' => $this->key()])->assertSessionHasNoErrors();
        $this->postReceipt($receipt, ['10', ''])->assertSessionHasNoErrors();
        $this->assertSame(0, ExtraMaterial::count());

        $waits = fn (): bool => str_contains($this->switchTo('estimator')->get(route('stock', $this->project->id))->assertOk()->getContent(), 'Yoxlama gözləyən materiallar');
        $this->switchTo('foreman')->post(route('requests.create', $this->project->id), [...$new, 'form_key' => $this->key()])->assertSessionHasNoErrors();
        $request = MaterialRequest::sole();
        $this->post(route('requests.send', $request->id))->assertSessionHasNoErrors();
        $this->assertTrue($waits());
        $this->switchTo('foreman')->post(route('requests.cancel', $request->id), ['reason' => 'Səhv yazmışam'])->assertSessionHasNoErrors();
        $this->assertFalse($waits());

        $receipt = $this->startReceipt(null);
        $this->post(route('receipts.line', $receipt->id), [...$new, 'form_key' => $this->key()])->assertSessionHasNoErrors();
        $this->postReceipt($receipt, ['5'])->assertSessionHasNoErrors();
        $this->assertTrue($waits());
        $this->switchTo('storekeeper')->post(route('receipts.cancel', $receipt->id), ['reason' => 'Səhv qaimə'])->assertSessionHasNoErrors();
        $this->assertFalse($waits());
    }

    /** A date box in the browser turns a year typed as "26" into 0026, and a posted movement cannot be corrected. */
    public function test_year_typed_with_two_digits_is_refused(): void
    {
        $item = $this->line('14', '100');
        $this->bring($item, '40');
        $text = 'Tarixi yoxlayın: ili dörd rəqəmlə yazın.';
        $this->move($item, 'ver', '10', ['happened_on' => '0026-12-20'])->assertSessionHasErrors(['happened_on' => $text]);
        $this->post(route('receipts.create', $this->project->id), ['source' => 'customer', 'received_on' => '0026-12-20', 'form_key' => $this->key()])->assertSessionHasErrors(['received_on' => $text]);
        $line = $this->decided($item, '10');
        $this->post(route('orders.store', $this->project->id), $this->orderForm([[$line, '10', '1']], ['expected_on' => '0026-12-20']))->assertSessionHasErrors(['expected_on' => $text]);
        $this->assertSame([1, 1, 0], [StockMovement::count(), Receipt::count(), PurchaseOrder::count()]);
    }

    public function test_going_back_puts_the_day_of_a_new_report_right(): void
    {
        $line = $this->line('14', '100');
        $other = $this->project->sites()->create(['code' => 'B02', 'name' => 'Bina B02']);
        $url = route('reports.create', $this->project->id);
        $form = ['site_id' => $line->site_id, 'work_date' => today()->format('Y-m-d'), 'weather' => 'clear', 'workers' => '12', 'form_key' => $this->key()];
        $this->switchTo('foreman')->post($url, $form)->assertSessionHasNoErrors();
        $right = [...$form, 'site_id' => $other->id, 'work_date' => today()->subDay()->format('Y-m-d'), 'weather' => 'rain'];
        $this->post($url, $right)->assertSessionHasNoErrors()->assertSessionMissing('warning');
        $report = DailyReport::sole();
        $this->assertSame([$other->id, $right['work_date'], 'rain'], [$report->site_id, $report->work_date->format('Y-m-d'), $report->weather]);
        $this->post($url, $form)->assertSessionMissing('warning');

        // With work already written the building stays, and the page says that nothing was saved.
        $this->fill($report->refresh(), [[$line, '5']]);
        $this->followingRedirects()->post($url, $right)->assertSee('artıq başlanıb, təkrar yazılmadı');
        $this->assertSame([$line->site_id, 'clear', 1], [$report->fresh()->site_id, $report->fresh()->weather, DailyReport::count()]);

        // A year typed as 0026 is a slip and not a date.
        $this->post($url, [...$form, 'work_date' => '0026-12-01', 'form_key' => $this->key()])->assertSessionHasErrors('work_date');
    }

    public function test_second_press_on_removing_from_a_report_is_no_error(): void
    {
        $line = $this->line('14', '100');
        $report = $this->report();
        $this->fill($report, [[$line, '5'], [$this->line('15', '100'), '6']]);
        $remove = route('reports.remove', [$report->id, 'is', $report->works()->first()->id]);
        foreach ([1, 2] as $press) {
            $this->delete($remove)->assertRedirect(route('reports.show', $report->id).'#isler')->assertSessionHas('success', 'Silindi.');
        }
        $this->assertSame(1, $report->works()->count());

        // A draft of someone else stays, and its existence is not told.
        $drop = route('reports.drop', [$this->project->id, $report->id]);
        $this->switchTo('manager')->delete($drop)->assertNotFound();
        $this->switchTo('foreman');
        foreach ([1, 2] as $press) {
            $this->delete($drop)->assertRedirect(route('reports', $this->project->id))->assertSessionHas('success', 'Qaralama silindi.');
        }
        $this->assertSame(0, DailyReport::count());
        $draft = $this->report();
        $this->meanwhile(fn () => DailyReport::whereKey($draft->id)->delete());
        $this->delete(route('reports.drop', [$this->project->id, $draft->id]))->assertSessionHas('success');
        $this->assertSame(0, DailyReport::count());
    }

    public function test_refusal_about_a_report_is_seen_although_its_form_is_gone(): void
    {
        $line = $this->line('14', '100');
        $report = $this->reported([[$line, '30']]);
        $page = route('reports.show', $report->id);
        $this->approve($report, 'director')->assertSessionHasNoErrors();
        $this->switchTo('manager')->from($page)->followingRedirects()->post(route('reports.back', $report->id), ['reason' => 'Həcm səhvdir'])->assertSee('Bu hesabat artıq təsdiqlənib və ya geri qaytarılıb.');
        $this->assertSame('approved', $report->fresh()->status);

        $this->switchTo('director')->post(route('reports.correct', $report->id), ['reason' => 'Səhv'])->assertSessionHasNoErrors();
        $new = $report->corrections()->sole();
        $this->fill($new, [[$line, '20']]);
        $this->post(route('reports.send', $new->id))->assertSessionHasNoErrors();
        $this->switchTo('manager')->from($page)->followingRedirects()->post(route('reports.correct', $report->id), ['reason' => 'Səhv'])->assertSee('Bu hesabata düzəlişi artıq Director yazıb.');
        $this->assertSame(1, $report->corrections()->count());
    }

    public function test_report_changed_while_it_was_being_approved(): void
    {
        $line = $this->line('14', '100');
        $report = $this->reported([[$line, '30']]);
        $version = $this->switchTo('manager')->versionOf(route('reports.show', $report->id));
        $this->meanwhile(function () use ($report, $line) {
            app(Reporting::class)->sendBack(DailyReport::find($report->id), 'Yoxlayın');
            app(Reporting::class)->putWork(DailyReport::find($report->id), $line, '90');
            app(Reporting::class)->send(DailyReport::find($report->id));
        });
        $this->post(route('reports.approve', $report->id), ['version' => $version])->assertSessionHasErrors('project');
        $this->assertSame('sent', $report->fresh()->status);
    }
}
