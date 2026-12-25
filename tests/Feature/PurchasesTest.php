<?php

namespace Tests\Feature;

use App\Models\ExtraMaterial;
use App\Models\LogEntry;
use App\Models\MaterialRequest;
use App\Models\MaterialRequestLine;
use App\Models\PurchaseOrder;
use App\Models\Receipt;
use App\Models\ReceiptLine;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Support\Supply\Supply;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\BuildsProject;
use Tests\TestCase;

/** Step 2b: the buyer's decisions, orders to suppliers and receipts. */
class PurchasesTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildProject();
    }

    public function test_ordered_100_received_60_leaves_40_open(): void
    {
        $item = $this->line('14', '100');
        $order = $this->ordered($item, '100');
        $this->assertSame('ordered', $order->status);
        $this->receive($order, '60');
        $this->assertSame('partial', $order->fresh()->status);
        $this->assertNumbers(['60', '40'], [$this->need($item)->onHand, $this->need($item)->onWay]);
        $this->switchTo('buyer')->get(route('orders.show', $order->id))
            ->assertSeeInOrder(['Qismən qəbul edilib', 'data-l="Sifariş">100 m²', 'data-l="Gəlib">60 m²', 'data-l="Açıq qalıb">40 m²'], false);
        $line = MaterialRequestLine::sole();
        $this->assertSame(['partial', 'partial'], [$line->status, $line->request->status]);

        // The next receipt offers exactly what is still open.
        $second = $this->startReceipt($order);
        $this->assertSame('40.0000', $second->lines->sole()->quantity);
        $this->postReceipt($second, ['40'])->assertSessionHasNoErrors();
        $this->assertSame(['received', 'done', 'done'], [$order->fresh()->status, $line->fresh()->status, $line->request->fresh()->status]);
        $this->assertNumbers(['100', '0'], [$this->need($item)->onHand, $this->need($item)->onWay]);
    }

    public function test_buyer_takes_from_the_store_buys_or_splits(): void
    {
        $item = $this->line('14', '500');
        $this->bring($item, '40');
        $again = ['excess_reason' => 'Başqa mərtəbə'];
        [$all, $none, $split] = [$this->ask($item, '30'), $this->ask($item, '50', $again), $this->ask($item, '100', $again)];
        $this->switchTo('buyer')->get(route('purchases'))->assertOk()->assertSee('Anbarda 40 m² var');
        foreach ([[$all, '30'], [$none, '0'], [$split, '40']] as [$line, $fromStock]) {
            $this->decide($line, $fromStock)->assertSessionHasNoErrors();
        }
        $this->assertSame(['done', 'progress', 'partial'], [$all->fresh()->status, $none->fresh()->status, $split->fresh()->status]);
        $this->assertNumbers(['0', '50', '60'], [$all->fresh()->toBuy(), $none->fresh()->toBuy(), $split->fresh()->toBuy()]);
        $page = $this->get(route('purchases'))->assertSee('Qərar gözləyən material yoxdur');
        $this->assertSame(['50', '60'], $page->viewData('toBuy')->flatten()->map(fn ($line) => qty($line->left))->all());
        // Deciding is not handing out: nothing has moved.
        $this->assertNumbers(['40'], [$this->stock($item)->at('stock')]);
    }

    public function test_refusal_brings_the_person_back_to_its_place(): void
    {
        [$roof, $wood] = [$this->line('14', '500'), $this->line('15', '80')];
        $this->bring($roof, '40');
        [$first, $second] = [$this->ask($roof, '100'), $this->ask($wood, '8')];
        $this->switchTo('buyer')->from(route('purchases'))->post(route('purchases.decide', $first->id), ['stock' => '41'])->assertRedirect(route('purchases').'#line'.$first->id);
        $this->from(route('purchases'))->post(route('purchases.decide', $first->id), ['stock' => 'abc'])->assertRedirect(route('purchases').'#line'.$first->id);
        $this->get(route('purchases'))->assertSee('id="line'.$first->id.'"', false);

        $request = route('requests.show', $first->request_id);
        $this->switchTo('foreman')->from($request)->post(route('requests.cancel', $first->request_id), ['reason' => ' '])->assertRedirect("{$request}#cancel");
        $this->get($request)->assertSee('id="cancel"', false);

        // In a long table the cursor stands in the first wrong box, and only there.
        $this->decide($first, '0');
        $this->decide($second, '0');
        $form = $this->orderForm([[$first, '100', '10'], [$second, 'abc', 'xyz']]);
        $page = $this->from(route('orders.create', $this->project->id))->followingRedirects()->post(route('orders.store', $this->project->id), $form)->assertSee('Qırmızı xanaları düzəldin.')->getContent();
        $this->assertSame(1, substr_count($page, 'autofocus'));
        $this->assertMatchesRegularExpression('/<input id="lines-'.$second->id.'-quantity"[^>]* autofocus/', $page);
    }

    public function test_every_waiting_material_shows_its_own_balance(): void
    {
        // Enough positions for a mix-up of numbers to show, in two buildings and outside the estimate.
        $here = ['B01-014' => '40', 'B01-015' => '7,5', 'B02-014' => '0', 'B01-016' => '120', 'B02-015' => '3', 'B01-017' => '0', 'B02-016' => '18', 'B01-018' => '66', 'B02-017' => '9', 'B01-019' => '1', 'B02-018' => '250', 'B01-020' => '0,25'];
        $items = [];
        foreach ($here as $code => $quantity) {
            [$site, $seq] = explode('-', $code);
            $items[$code] = $this->line(ltrim($seq, '0'), '500', $site);
            if ($quantity !== '0') {
                $this->bring($items[$code], $quantity);
            }
        }
        $extra = ExtraMaterial::forceCreate(['project_id' => $this->project->id, 'site_id' => $items['B01-014']->site_id, 'name' => 'Vint', 'unit' => 'ədəd', 'reason' => 'Bərkitmək üçün', 'user_id' => $this->people['pricer']->id]);
        $this->bring($extra, '33');
        // Asked for in the opposite order, so the place in the list says nothing about the number.
        $this->ask($extra, '1');
        foreach (array_reverse($items) as $item) {
            $this->ask($item, '1');
        }
        $page = $this->switchTo('buyer')->get(route('purchases'))->assertOk();
        $shown = $page->viewData('waiting')->mapWithKeys(fn ($line) => [$line->item()->code() => qty($line->here)])->all();
        $this->assertEquals([...$here, $extra->code() => '33'], $shown);
        $this->assertSame(2, substr_count($page->getContent(), 'Anbarda yoxdur.'));

        // The same for the figures of a request, asked for in one go.
        $needs = Supply::needs($this->project, [$extra, ...array_values($items)]);
        $this->assertCount(13, $needs);
        foreach ($items as $code => $item) {
            $this->assertSame([$here[$code], '1'], [qty($needs[$item->ref()]->onHand), qty($needs[$item->ref()]->requested)], $code);
        }
    }

    public function test_decision_is_checked_and_can_be_taken_back(): void
    {
        $item = $this->line('14', '500');
        $this->bring($item, '40');
        $line = $this->ask($item, '100');
        foreach (['41' => 'Anbarda cəmi 40 m² var.', '101' => 'Sifarişdə cəmi 100 m² var.', '-1' => 'Rəqəm mənfi ola bilməz.', '' => 'Bu xananı doldurun.'] as $wrong => $text) {
            $this->decide($line, $wrong)->assertSessionHasErrorsIn("line{$line->id}", ['stock' => $text]);
        }
        $this->from(route('purchases'))->followingRedirects()->post(route('purchases.decide', $line->id), ['stock' => '41'])->assertSee('Anbarda cəmi 40 m² var.')->assertSee('value="41"', false);
        $this->assertNull($line->fresh()->stock_quantity);

        $this->decide($line, '40')->assertSessionHasNoErrors();
        $this->post(route('purchases.decide', $line->id), ['undo' => 1])->assertSessionHasNoErrors();
        $this->assertSame([null, 'waiting', 'sent'], [$line->fresh()->stock_quantity, $line->fresh()->status, $line->request->fresh()->status]);
        $this->decide($line, '40')->assertSessionHasNoErrors();
        $order = $this->buy([[$line, '60', '10']]);
        $this->from(route('requests.show', $line->request_id))->followingRedirects()->post(route('purchases.decide', $line->id), ['undo' => 1])->assertSee('B01-014: bu material artıq təchizatçıya sifariş olunub.');
        // A cancelled order with nothing received gives the decision back.
        $this->post(route('orders.cancel', $order->id), ['reason' => 'Bahadır'])->assertSessionHasNoErrors();
        $this->post(route('purchases.decide', $line->id), ['undo' => 1])->assertSessionHasNoErrors();
    }

    public function test_one_request_makes_several_orders_but_not_more_than_asked(): void
    {
        $item = $this->line('14', '500');
        $line = $this->ask($item, '100');
        $this->decide($line, '0');
        $this->buy([[$line, '60', '10']]);
        $url = route('orders.create', $this->project->id);
        $this->get($url)->assertOk()->assertSee('data-l="Almaq lazımdır">40 m²', false);
        $this->post(route('orders.store', $this->project->id), $this->orderForm([[$line, '41', '11']]))->assertSessionHasErrors("lines.{$line->id}.excess_reason");
        $this->from($url)->followingRedirects()->post(route('orders.store', $this->project->id), $this->orderForm([[$line, '41', '11']], ['terms' => '30 gün']))
            ->assertSee('Almaq lazımdır: 40 m². Artıq alırsınızsa, səbəbini yazın.')->assertSee('value="41"', false)->assertSee('value="30 gün"', false);
        $this->assertSame(1, PurchaseOrder::count());

        $this->buy([[$line, '40', '11']]);
        $this->assertNumbers(['100', '0'], [$this->need($item)->onWay, $this->need($item)->requested]);
        $this->get($url)->assertSee('satın alınmalı material yoxdur');
        $extra = $this->buy([[$line, '5', '11']], ['lines' => [$line->id => ['excess_reason' => 'Bütöv bağlama']]]);
        $this->assertSame([3, 'Bütöv bağlama'], [$extra->number, $extra->lines->sole()->excess_reason]);
    }

    public function test_order_total_is_rounded_line_by_line(): void
    {
        [$first, $second] = [$this->ask($this->line('14', '3'), '3'), $this->ask($this->line('15', '3'), '3')];
        $this->decide($first, '0');
        $this->decide($second, '0');
        // 3 × 0,335 = 1,005, so 1,01 twice: 2,02 and not 2,01.
        $order = $this->buy([[$first, '3', '0,335'], [$second, '3', '0,335']], ['delivery_cost' => '10,50', 'expected_on' => '2027-01-15']);
        $this->assertSame(['1.01', '12.52'], [(string) $order->lines[0]->total(), (string) $order->total()]);
        $this->get(route('orders.show', $order->id))->assertSee('12,52 AZN')->assertSee('15.01.2027')->assertDontSee('natamam');
    }

    public function test_unknown_price_is_not_zero(): void
    {
        [$known, $unknown, $free] = [$this->line('14', '9'), $this->line('15', '9'), $this->line('16', '9')];
        $lines = array_map(fn ($item) => $this->ask($item, '5'), [$known, $unknown, $free]);
        foreach ($lines as $line) {
            $this->decide($line, '0');
        }
        $order = $this->buy([[$lines[0], '5', '10'], [$lines[1], '5', ''], [$lines[2], '5', '0']]);
        $this->assertSame(['10.0000', null, '0.0000'], $order->lines->pluck('price')->all());
        $this->get(route('orders.show', $order->id))->assertSee('50,00 AZN')->assertSee('natamam')->assertSee('məlum deyil');
        $this->receive($order, '5', '5', '5');
        $this->assertNumbers(['50', 'unknown', '0'], [$this->stock($known)->value(), $this->stock($unknown)->value(), $this->stock($free)->value()]);
    }

    public function test_order_without_any_price_has_no_sum(): void
    {
        $order = $this->ordered($this->line('14', '9'), '5', '');
        foreach ([route('orders.show', $order->id), route('purchases'), route('suppliers.show', $this->supplier->id)] as $page) {
            $this->get($page)->assertSee('məlum deyil')->assertDontSee('0,00 AZN')->assertDontSee('natamam');
        }
        // Delivery alone is known: that much is shown, and that it is not all.
        $order = $this->buy([[$this->decided($this->line('15', '9'), '5'), '5', '']], ['delivery_cost' => '30']);
        foreach ([route('orders.show', $order->id), route('purchases'), route('suppliers.show', $this->supplier->id)] as $page) {
            $this->get($page)->assertSee('30,00 AZN')->assertSee('natamam');
        }
    }

    public function test_draft_order_is_seen_only_by_those_who_buy(): void
    {
        $item = $this->line('14', '500');
        $line = $this->ask($item, '100');
        $this->decide($line, '0');
        $order = $this->buy([[$line, '60', '10']], ['action' => 'draft']);
        $this->assertSame(['draft', null], [$order->status, $order->ordered_at]);
        $this->assertNumbers(['0', '100'], [$this->need($item)->onWay, $this->need($item)->requested]);
        // What is already in a draft is not offered for another order.
        $this->get(route('orders.create', $this->project->id))->assertSee('data-l="Almaq lazımdır">40 m²', false);
        $this->get(route('orders.show', $order->id))->assertOk()->assertSee('Sifariş ver');
        $this->switchTo('director')->get(route('orders.show', $order->id))->assertOk();
        foreach (['manager', 'storekeeper', 'finance'] as $role) {
            $this->switchTo($role)->get(route('orders.show', $order->id))->assertNotFound();
            $this->get(route('purchases'))->assertOk()->assertDontSee('Metal MMC');
        }
        $this->switchTo('storekeeper')->post(route('receipts.create', $this->project->id), ['source' => 'company', 'order_id' => $order->id, 'received_on' => today()->format('Y-m-d'), 'form_key' => $this->key()])->assertNotFound();
    }

    /** Thrown away or not, it was never placed, so it concerns nobody else. */
    public function test_cancelled_draft_stays_between_those_who_buy(): void
    {
        $order = $this->buy([[$this->decided($this->line('14', '100'), '10'), '10', '13,57']], ['action' => 'draft']);
        $this->post(route('orders.cancel', $order->id), ['reason' => 'Səhv'])->assertSessionHasNoErrors();
        $title = "Sifariş № {$order->number}";
        foreach (['manager', 'storekeeper', 'finance'] as $role) {
            $this->switchTo($role)->get(route('orders.show', $order->id))->assertNotFound();
            $this->get(route('purchases'))->assertOk()->assertDontSee($title);
            $this->get(route('suppliers.show', $this->supplier->id))->assertOk()->assertDontSee($title);
        }
        $this->switchTo('director')->get(route('orders.show', $order->id))->assertOk()->assertSee('Ləğv edilib. Səbəb: Səhv');
    }

    public function test_order_names_the_person_who_placed_it(): void
    {
        $line = $this->decided($this->line('14', '100'), '10');
        $order = $this->buy([[$line, '10', '1']], ['action' => 'draft']);
        $url = route('orders.show', $order->id);
        $this->switchTo('director')->put(route('orders.update', $order->id), $this->orderForm([[$line, '10', '1']], ['version' => $this->versionOf($url)]))->assertSessionHasNoErrors();
        $this->get($url)->assertSee('Sifariş verdi: Director');
    }

    public function test_every_undecided_material_is_shown_or_counted(): void
    {
        $item = $this->line('14', '100000');
        $request = MaterialRequest::create(['project_id' => $this->project->id, 'number' => 1, 'user_id' => $this->people['foreman']->id, 'status' => 'sent', 'sent_at' => now()]);
        $rows = fn (int $count) => array_map(fn (int $n) => ['request_id' => $request->id, 'site_id' => $item->site_id, 'estimate_line_id' => $item->id, 'quantity' => '1', 'needed_on' => today()->addDays($n)->format('Y-m-d'), 'status' => 'waiting', 'form_key' => $this->key(), 'created_at' => now(), 'updated_at' => now()], range(1, $count));
        MaterialRequestLine::insert($rows(200));
        $this->switchTo('buyer');
        $this->assertSame(200, substr_count($this->get(route('purchases'))->assertDontSee('qərar gözləyir, burada')->getContent(), 'class="task"'));
        MaterialRequestLine::insert($rows(5));
        $this->assertSame(200, substr_count($this->get(route('purchases'))->assertSee('Cəmi 205 material qərar gözləyir, burada ilk 200 material var.')->getContent(), 'class="task"'));
    }

    public function test_draft_order_is_changed_and_placed(): void
    {
        $line = $this->ask($this->line('14', '500'), '100');
        $this->decide($line, '0');
        $order = $this->buy([[$line, '60', '10']], ['action' => 'draft']);
        $url = route('orders.show', $order->id);
        $version = fn () => $this->versionOf($url);
        $seen = $version();
        $save = fn (string $quantity, string $version, string $action) => $this->from($url)->put(route('orders.update', $order->id), $this->orderForm([[$line, $quantity, '12']], compact('version', 'action')));
        $save('70', $seen, 'draft')->assertSessionHasNoErrors();
        $save('80', $seen, 'draft')->assertSessionHasErrors('project');
        $this->assertSame('70.0000', $order->lines()->sole()->quantity);
        $this->switchTo('buyer');
        $save('100', $version(), 'place')->assertSessionHasNoErrors();
        $this->assertSame(['ordered', 1], [$order->fresh()->status, PurchaseOrder::count()]);
        $this->assertDatabaseHas('log_entries', ['text' => 'Təchizatçıya sifariş № 1 verildi: Metal MMC']);
        // A placed order does not change any more.
        $this->put(route('orders.update', $order->id), $this->orderForm([[$line, '1', '1']]))->assertSessionHas('warning', PurchaseOrder::FIXED);
        $this->assertSame('100.0000', $order->lines()->sole()->quantity);
    }

    public function test_wrong_order_is_refused_and_nothing_is_lost(): void
    {
        $line = $this->ask($this->line('14', '500'), '100');
        $url = route('orders.store', $this->project->id);
        // The decision has not been made yet.
        $this->switchTo('buyer')->post($url, $this->orderForm([[$line, '10', '1']]))->assertSessionHasErrors('lines');
        $this->decide($line, '0');
        $this->post($url, $this->orderForm([[$line, '10', '1']], ['supplier_id' => '']))->assertSessionHasErrors('supplier_id');
        $this->post($url, $this->orderForm([]))->assertSessionHasErrors('lines');
        $this->post($url, $this->orderForm([[$line, 'on', 'beş']], ['delivery_cost' => '-1']))->assertSessionHasErrors('delivery_cost');
        $this->post($url, $this->orderForm([[$line, 'on', 'beş']]))->assertSessionHasErrors(["lines.{$line->id}.quantity", "lines.{$line->id}.price"]);
        // Material of one project is not ordered for another.
        $other = $this->makeProject('Bağça');
        $other->members()->attach($this->people['buyer']);
        $this->post(route('orders.store', $other->id), $this->orderForm([[$line, '10', '1']]))->assertSessionHasErrors('lines');
        $this->assertSame(0, PurchaseOrder::count());
    }

    /** Asked for 100, ordered 60, and 80 arrived: 20 are left to buy, not 40. */
    public function test_surplus_that_arrived_is_not_bought_again(): void
    {
        $item = $this->line('14', '100');
        $line = $this->ask($item, '100', send: false);
        $this->post(route('requests.line', $line->request_id), $this->requestForm($this->line('15', '100'), '100'))->assertSessionHasNoErrors();
        $this->post(route('requests.send', $line->request_id))->assertSessionHasNoErrors();
        [, $whole] = $line->request->lines->each(fn ($each) => $this->decide($each, '0')->assertSessionHasNoErrors())->all();
        $order = $this->buy([[$line, '60', '10']]);
        $this->postReceipt($this->startReceipt($order), ['80'], ['confirm_over' => 1])->assertSessionHasNoErrors();
        $this->assertNumbers(['80', '0', '20', '20'], [$this->need($item)->onHand, $this->need($item)->onWay, $this->need($item)->requested, $this->need($item)->toBuy()]);
        $left = fn () => $this->switchTo('buyer')->get(route('purchases'))->viewData('toBuy')->flatten()->mapWithKeys(fn ($line) => [$line->id => qty($line->left)])->all()[$line->id] ?? null;
        $this->assertSame('20', $left());
        $this->get(route('requests.show', $line->request_id))->assertSee('Təchizatçıya sifariş: 60, gəlib: 80 m²');
        $this->post(route('orders.store', $this->project->id), $this->orderForm([[$line, '21', '10']]))->assertSessionHasErrors("lines.{$line->id}.excess_reason");
        // Of the other material all 100 came on an order of 60: it is not offered any more, though the request is still open.
        $placed = $this->buy([[$whole, '60', '10']]);
        $draft = $this->buy([[$whole, '40', '10']], ['action' => 'draft']);
        $this->postReceipt($this->startReceipt($placed), ['100'], ['confirm_over' => 1])->assertSessionHasNoErrors();
        $this->assertSame(['done', 'partial', '20'], [$whole->fresh()->status, $line->request->fresh()->status, $left()]);
        $offered = fn (string $url) => $this->get($url)->viewData('lines')->pluck('id')->all();
        $this->assertSame([$line->id], $offered(route('orders.create', $this->project->id)));
        // A draft that has it already still shows it.
        $this->assertSame([$line->id, $whole->id], $offered(route('orders.show', $draft->id)));
    }

    public function test_cancelled_order_frees_what_has_not_arrived(): void
    {
        $item = $this->line('14', '100');
        $order = $this->ordered($item, '100');
        $this->receive($order, '60');
        $late = $this->startReceipt($order);
        $url = route('orders.cancel', $order->id);
        $this->switchTo('storekeeper')->post($url, ['reason' => 'x'])->assertForbidden();
        $this->switchTo('buyer')->post($url, ['reason' => ''])->assertSessionHasErrorsIn('cancel', ['reason']);
        $this->post($url, ['reason' => 'Təchizatçı gecikir'])->assertSessionHasNoErrors();
        $this->assertSame(['cancelled', 'Təchizatçı gecikir', 'partial'], [$order->fresh()->status, $order->fresh()->cancel_reason, MaterialRequestLine::sole()->status]);
        $need = $this->need($item);
        $this->assertNumbers(['60', '0', '40'], [$need->onHand, $need->onWay, $need->requested]);
        $this->assertSame(['40'], $this->get(route('purchases'))->viewData('toBuy')->flatten()->map(fn ($line) => qty($line->left))->all());
        $this->post($url, ['reason' => 'x'])->assertSessionHasErrors('project');
        // A receipt started before the cancellation cannot slip in.
        $this->switchTo('storekeeper')->postReceipt($late, ['40'])->assertSessionHasErrors('lines');
        $this->assertNumbers(['60'], [$this->stock($item)->onHand()]);
        $this->assertTrue(LogEntry::where('text', 'Təchizatçıya sifariş № 1 ləğv edildi: Təchizatçı gecikir')->exists());
    }

    public function test_ordered_material_is_not_cancelled_in_the_request(): void
    {
        $order = $this->ordered($this->line('14', '100'), '100');
        $line = MaterialRequestLine::sole();
        $this->post(route('requests.cancel', $line->request_id), ['reason' => 'x'])->assertSessionHasErrorsIn('cancel', ['reason' => 'Material artıq təchizatçıya sifariş olunub (№ 1). Əvvəlcə həmin sifarişi ləğv edin.']);
        $this->post(route('orders.cancel', $order->id), ['reason' => 'x']);
        $this->post(route('requests.cancel', $line->request_id), ['reason' => 'x'])->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $line->fresh()->status);
    }

    public function test_second_press_makes_no_second_order_or_receipt(): void
    {
        $item = $this->line('14', '100');
        $line = $this->ask($item, '100');
        $this->decide($line, '0');
        $form = $this->orderForm([[$line, '60', '10']]);
        foreach (range(1, 2) as $_) {
            $this->post(route('orders.store', $this->project->id), $form)->assertSessionHasNoErrors()->assertRedirect(route('orders.show', PurchaseOrder::sole()->id));
        }
        $form = ['source' => 'company', 'order_id' => PurchaseOrder::sole()->id, 'received_on' => today()->format('Y-m-d'), 'form_key' => $this->key()];
        $this->switchTo('storekeeper');
        foreach (range(1, 2) as $_) {
            $this->post(route('receipts.create', $this->project->id), $form)->assertSessionHasNoErrors();
        }
        $this->assertSame([1, 1], [Receipt::count(), ReceiptLine::count()]);
        foreach (range(1, 2) as $_) {
            $this->postReceipt(Receipt::sole(), ['60'])->assertSessionHasNoErrors();
        }
        $this->assertSame(1, StockMovement::count());
        $this->assertNumbers(['60'], [$this->stock($item)->onHand()]);
    }

    public function test_more_than_ordered_must_be_confirmed(): void
    {
        $item = $this->line('14', '100');
        $order = $this->ordered($item, '100');
        $receipt = $this->startReceipt($order);
        $line = $receipt->lines->sole();
        $this->get(route('receipts.show', $receipt->id))->assertDontSee('confirm_over', false);
        $this->postReceipt($receipt, ['120'])->assertSessionHasErrors(["lines.{$line->id}.quantity" => 'Sifarişdə 100 m² qalıb, siz 120 yazmısınız.', 'over']);
        $this->assertSame([0, null], [StockMovement::count(), $receipt->fresh()->posted_at]);
        $this->followingRedirects()->from(route('receipts.show', $receipt->id))->postReceipt($receipt, ['120'])->assertSee('name="confirm_over"', false)->assertSee('value="120"', false);
        $this->postReceipt($receipt, ['120'], ['confirm_over' => 1])->assertSessionHasNoErrors();
        $this->assertSame('received', $order->fresh()->status);
        $this->assertNumbers(['120', '0'], [$this->need($item)->onHand, $this->need($item)->onWay]);
    }

    public function test_material_that_did_not_arrive_is_left_out(): void
    {
        [$first, $second] = [$this->line('14', '100'), $this->line('15', '100')];
        [$one, $two] = [$this->ask($first, '10'), $this->ask($second, '20')];
        $this->decide($one, '0');
        $this->decide($two, '0');
        $order = $this->buy([[$one, '10', '1'], [$two, '20', '1']]);
        $receipt = $this->startReceipt($order);
        $this->postReceipt($receipt, ['', ''])->assertSessionHasErrors('lines');
        $this->postReceipt($receipt, ['10', ''])->assertSessionHasNoErrors();
        $this->assertSame([1, 'partial', 'done', 'progress'], [$receipt->lines()->count(), $order->fresh()->status, $one->fresh()->status, $two->fresh()->status]);
        $this->assertNumbers(['10', '0', '20'], [$this->stock($first)->onHand(), $this->stock($second)->onHand(), $this->need($second)->onWay]);
    }

    public function test_receipt_without_an_order(): void
    {
        $item = $this->line('14', '100');
        $url = route('receipts.create', $this->project->id);
        $form = ['source' => 'company', 'received_on' => today()->format('Y-m-d'), 'form_key' => $this->key()];
        $this->switchTo('storekeeper')->get($url)->assertOk()->assertSee('Şirkət alıb')->assertSee('Sifarişçi verib');
        $this->post($url, $form)->assertSessionHasErrors('supplier_id');
        $this->post($url, [...$form, 'supplier_id' => $this->supplier->id, 'received_on' => today()->addDay()->format('Y-m-d')])->assertSessionHasErrors('received_on');
        $this->post($url, [...$form, 'source' => 'başqa'])->assertSessionHasErrors('source');
        $this->assertSame(0, Receipt::count());

        // A storekeeper who may not see prices cannot type one either.
        $receipt = $this->startReceipt(null);
        $this->get(route('receipts.line', [$receipt->id, 'movqe' => $item->ref()]))->assertOk()->assertDontSee('name="price"', false);
        $this->post(route('receipts.line', $receipt->id), ['movqe' => $item->ref(), 'quantity' => '10', 'price' => '99', 'form_key' => $this->key()])->assertSessionHasNoErrors();
        $this->postReceipt($receipt, ['10'])->assertSessionHasNoErrors();
        $this->assertNull($receipt->lines()->sole()->price);
        $this->assertNumbers(['10', 'unknown'], [$this->stock($item)->onHand(), $this->stock($item)->value()]);
        $this->assertSame([$this->supplier->id, 'Metal MMC'], [$receipt->fresh()->supplier_id, StockMovement::sole()->given_by]);
        $this->bring($item, '10', '12,5');
        $this->assertNumbers(['12.5'], [$this->stock($item)->averagePrice()]);
        $this->get(route('receipts.line', [$this->startReceipt(null, who: 'pricer')->id, 'movqe' => $item->ref()]))->assertSee('name="price"', false);
    }

    public function test_new_material_in_a_receipt_waits_for_the_estimator(): void
    {
        $main = $this->line('14', '100');
        $receipt = $this->startReceipt(null);
        $url = route('receipts.line', $receipt->id);
        $this->get("{$url}?elave=1")->assertOk()->assertSee('Bu əlavə detaldır?');
        $form = ['name' => 'Bolt M8', 'unit' => 'ədəd', 'site_id' => $main->site_id, 'extra_reason' => 'Bərkitmə', 'quantity' => '200', 'form_key' => $this->key()];
        $this->post($url, $form)->assertSessionHasErrors('esas');
        $this->post($url, [...$form, 'esas' => $main->ref()])->assertSessionHasNoErrors();
        $extra = ExtraMaterial::sole();
        $this->assertSame($main->id, $extra->parent_line_id);
        $this->switchTo('estimator')->get(route('stock', $this->project->id))->assertDontSee('Bolt M8');
        $this->switchTo('storekeeper')->postReceipt($receipt, ['200'])->assertSessionHasNoErrors();
        $this->get(route('stock', $this->project->id))->assertSee('Yoxlama gözləyən materiallar')->assertSee('Bolt M8')->assertDontSee('Təsdiqlə');

        // There is no button for it, the page says why, and the server refuses all the same.
        $page = route('stock.item', [$this->project->id, $extra->ref()]);
        $issue = route('stock.move', [$this->project->id, $extra->ref(), 'ver']);
        $this->get($page)->assertSee('təsdiq edənə qədər sahəyə verilmir')->assertDontSee($issue)->assertSee(route('stock.move', [$this->project->id, $extra->ref(), 'silinme']));
        $this->get($issue)->assertRedirect($page)->assertSessionMissing('warning');
        $this->get(route('stock.move', [$this->project->id, $extra->ref(), 'qaytar']))->assertRedirect($page)->assertSessionHas('warning');
        $this->move($extra, 'ver', '10')->assertSessionHasErrors('quantity');
        $this->assertNumbers(['200', '0'], [$this->stock($extra)->at('stock'), $this->stock($extra)->at('site')]);
        $this->post(route('extras.approve', $extra->id))->assertForbidden();
        $this->switchTo('estimator')->get(route('stock', $this->project->id))->assertSee('Təsdiqlə');
        $this->post(route('extras.approve', $extra->id))->assertSessionHasNoErrors();
        $this->assertSame($this->people['estimator']->id, $extra->fresh()->approved_by);
        $this->get($page)->assertDontSee('təsdiq edənə qədər sahəyə verilmir')->assertSee($issue);
        $this->move($extra, 'ver', '10')->assertSessionHasNoErrors();
        $this->assertNumbers(['190', '10'], [$this->stock($extra)->at('stock'), $this->stock($extra)->at('site')]);
    }

    public function test_draft_receipt_keeps_what_was_typed(): void
    {
        [$first, $second] = [$this->line('14', '100'), $this->line('15', '100')];
        $receipt = $this->startReceipt(null, who: 'pricer');
        $add = fn ($item) => $this->post(route('receipts.line', $receipt->id), ['movqe' => $item->ref(), 'quantity' => '1', 'form_key' => $this->key()])->assertSessionHasNoErrors();
        $add($first);
        $line = $receipt->lines()->sole();
        $this->post(route('receipts.save', $receipt->id), ['action' => 'add', 'lines' => [$line->id => ['quantity' => '25,5', 'price' => '3,2']]])->assertRedirect(route('receipts.line', $receipt->id));
        $this->assertSame(['25.5000', '3.2000'], [$line->fresh()->quantity, $line->fresh()->price]);
        $add($second);
        $other = $receipt->lines()->get()->last();
        $this->post(route('receipts.save', $receipt->id), ['action' => "remove-{$other->id}", 'lines' => [$line->id => ['quantity' => '26'], $other->id => ['quantity' => '9']]])->assertRedirect(route('receipts.show', $receipt->id));
        $this->assertSame([$line->id, '26.0000', '3.2000'], [$receipt->lines()->sole()->id, $line->fresh()->quantity, $line->fresh()->price]);
        $this->post(route('receipts.save', $receipt->id), ['action' => 'post', 'lines' => [$line->id => ['quantity' => 'çox']]])->assertSessionHasErrors("lines.{$line->id}.quantity");
        $this->assertSame(0, StockMovement::count());
    }

    public function test_line_added_in_another_window_is_not_lost(): void
    {
        [$first, $second] = [$this->line('14', '100'), $this->line('15', '100')];
        $receipt = $this->startReceipt(null);
        $add = fn ($item, string $quantity) => $this->post(route('receipts.line', $receipt->id), ['movqe' => $item->ref(), 'quantity' => $quantity, 'form_key' => $this->key()])->assertSessionHasNoErrors();
        $add($first, '10');
        $seen = $receipt->lines()->sole();
        $add($second, '25');
        [$page, $save] = [route('receipts.show', $receipt->id), route('receipts.save', $receipt->id)];
        // The first window knows of one line only.
        $form = ['lines' => [$seen->id => ['quantity' => '12']]];
        $this->from($page)->post($save, ['action' => 'post', ...$form])->assertRedirect($page)->assertSessionHasErrors('lines');
        $this->assertSame([0, 2], [StockMovement::count(), $receipt->lines()->count()]);
        // What was typed stays, and the other line comes with its own quantity.
        $this->from($page)->followingRedirects()->post($save, ['action' => 'post', ...$form])->assertSee('başqa pəncərədə material əlavə edilib')->assertSee('value="12"', false)->assertSee('value="25"', false);
        $this->post($save, ['action' => 'add', ...$form])->assertSessionHasNoErrors();
        $this->assertSame(['12.0000', '25.0000'], $receipt->lines()->pluck('quantity')->all());
        // An empty box still means that nothing has arrived.
        $this->postReceipt($receipt, ['12', ''])->assertSessionHasNoErrors();
        $this->assertNumbers(['12', '0'], [$this->stock($first)->onHand(), $this->stock($second)->onHand()]);
    }

    public function test_draft_receipt_belongs_to_its_author(): void
    {
        $receipt = $this->startReceipt(null);
        $this->post(route('receipts.attach', $receipt->id), ['photo' => $this->picture('qaimə.jpg')])->assertSessionHasNoErrors();
        $file = $receipt->attachments->sole();
        foreach (['director', 'estimator', 'pricer'] as $role) {
            $this->switchTo($role)->get(route('receipts.show', $receipt->id))->assertNotFound();
            $this->get(route('files.show', $file->id))->assertNotFound();
            $this->get(route('stock', $this->project->id))->assertDontSee('Qəbullar');
        }
        $this->switchTo('estimator')->post(route('receipts.save', $receipt->id), ['action' => 'post'])->assertNotFound();
        $drop = route('receipts.drop', [$this->project->id, $receipt->id]);
        $this->delete($drop)->assertNotFound();
        $this->switchTo('storekeeper')->get(route('stock', $this->project->id))->assertSee('Qaralama');
        $this->delete($drop)->assertSessionHasNoErrors();
        $this->assertSame([0, []], [Receipt::count(), Storage::disk('local')->allFiles()]);
    }

    public function test_old_documents_stay_within_reach(): void
    {
        $common = ['project_id' => $this->project->id, 'user_id' => $this->people['buyer']->id, 'created_at' => now(), 'updated_at' => now()];
        $rows = function (callable $row) use (&$common) {
            return array_map(fn (int $n) => [...$common, ...$row($n)], range(1, 60));
        };
        MaterialRequest::insert($rows(fn (int $n) => ['number' => $n, 'status' => 'sent', 'sent_at' => now()]));
        $common += ['form_key' => null, 'supplier_id' => $this->supplier->id];
        PurchaseOrder::insert($rows(fn (int $n) => ['number' => $n, 'status' => 'ordered', 'ordered_at' => now(), 'form_key' => $this->key()]));
        Receipt::insert($rows(fn (int $n) => ['waybill_number' => "Q{$n}-", 'source' => 'company', 'received_on' => today(), 'posted_at' => now(), 'form_key' => $this->key()]));
        $this->switchTo('buyer');
        foreach ([
            route('requests', $this->project->id) => ['Sifariş № %d<', 'sehife'],
            route('purchases') => ['Sifariş № %d,', 'sehife'],
            route('stock', $this->project->id) => ['qaimə № Q%d-', 'sehife'],
            route('suppliers.show', $this->supplier->id) => ['Sifariş № %d<', 'sifaris'],
            route('suppliers.show', [$this->supplier->id, 'sifaris' => 2]) => ['qaimə № Q%d-', 'qebul'],
        ] as $url => [$text, $page]) {
            $seen = [];
            for ($next = $url, $turns = 0; $next && $turns < 5; $turns++) {
                $html = $this->get($next)->assertOk()->getContent();
                foreach (range(1, 60) as $number) {
                    if (str_contains($html, sprintf($text, $number))) {
                        $seen[] = $number;
                    }
                }
                $next = preg_match('/href="([^"]*[?;]'.$page.'=\d+(#\w+)?)">Əvvəlkilər</', $html, $found) ? html_entity_decode($found[1]) : null;
            }
            sort($seen);
            $this->assertSame(range(1, 60), $seen, $url);
            $this->assertGreaterThan(1, $turns, $url);
        }
        $this->get(route('purchases', ['sehife' => 2]))->assertSee('Yenilər');
        foreach (['0', '-1', 'x', '999999999999999999999'] as $odd) {
            $this->get(route('purchases', ['sehife' => $odd]))->assertOk();
        }
    }

    public function test_posted_receipt_does_not_change(): void
    {
        $item = $this->line('14', '100');
        $receipt = $this->receive($this->ordered($item, '100'), '60');
        $this->delete(route('receipts.drop', [$this->project->id, $receipt->id]))->assertSessionHasErrors('project');
        $this->post(route('receipts.line', $receipt->id), ['movqe' => $item->ref(), 'quantity' => '5', 'form_key' => $this->key()])->assertSessionHasErrors('project');
        $this->post(route('receipts.save', $receipt->id), ['action' => 'keep', 'lines' => [$receipt->lines->sole()->id => ['quantity' => '1']]])->assertSessionHasErrors('project');
        $this->get(route('receipts.line', $receipt->id))->assertRedirect(route('receipts.show', $receipt->id));
        $this->assertSame(['60.0000', 1], [$receipt->lines()->sole()->quantity, StockMovement::count()]);
    }

    public function test_waybill_opens_only_after_the_rights_are_checked(): void
    {
        $receipt = $this->receive($this->ordered($this->line('14', '100'), '100'), '60');
        $url = route('receipts.attach', $receipt->id);
        $this->post($url, [])->assertSessionHasErrors(['photo' => 'Fayl seçin.']);
        $this->post($url, ['photo' => $this->upload('qaime.pdf', "MZ\x90\x00 program")])->assertSessionHasErrors('photo');
        $this->post($url, ['photo' => $this->upload('qaime.jpg', "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF")])->assertSessionHasNoErrors();
        $file = $receipt->attachments()->sole();
        $this->assertSame(['application/pdf', 'pdf', 'qaime.jpg'], [$file->mime, pathinfo($file->path, PATHINFO_EXTENSION), $file->original_name]);
        // It has the supplier's prices on it: it opens to those who receive the goods or see order prices.
        foreach (['director', 'pricer', 'estimator', 'buyer', 'storekeeper', 'finance'] as $role) {
            $this->switchTo($role)->get(route('files.show', $file->id))->assertOk()->assertHeader('Content-Type', 'application/pdf');
            $this->get(route('receipts.show', $receipt->id))->assertSee(route('files.show', $file->id));
        }
        foreach (['manager', 'foreman'] as $role) {
            $this->switchTo($role)->get(route('files.show', $file->id))->assertNotFound();
            $this->get(route('receipts.show', $receipt->id))->assertOk()->assertSee('Qaimədə qiymətlər var')->assertDontSee(route('files.show', $file->id))->assertDontSee('qaime.jpg');
        }
        foreach (['admin', 'customer'] as $role) {
            $this->switchTo($role)->get(route('files.show', $file->id))->assertNotFound();
        }
        $this->switchTo('storekeeper');
        $this->project->members()->detach($this->people['storekeeper']);
        $this->get(route('files.show', $file->id))->assertNotFound();
        $this->assertStringNotContainsString('public', Storage::disk('local')->path($file->path));
    }

    public function test_cancelled_receipt_opens_the_order_again(): void
    {
        $item = $this->line('14', '100');
        $order = $this->ordered($item, '100');
        $receipt = $this->receive($order, '100');
        $this->assertSame('received', $order->fresh()->status);
        $url = route('receipts.cancel', $receipt->id);
        $this->post($url, ['reason' => ''])->assertSessionHasErrorsIn('cancel', ['reason']);
        $this->post($url, ['reason' => 'Səhv qaimə'])->assertSessionHasNoErrors();
        $line = MaterialRequestLine::sole();
        $this->assertSame(['ordered', 'progress', 'sent'], [$order->fresh()->status, $line->status, $line->request->status]);
        $this->assertNumbers(['0', '100'], [$this->need($item)->onHand, $this->need($item)->onWay]);
        // The receipt and its movement stay in the history.
        $this->assertSame([1, 2], [Receipt::whereNotNull('posted_at')->count(), StockMovement::count()]);
        $this->get(route('receipts.show', $receipt->id))->assertSee('Ləğv edilib: Səhv qaimə');
        $this->post($url, ['reason' => 'x'])->assertSessionHasErrorsIn('cancel', ['reason' => 'Bu qəbul artıq ləğv edilib.']);
        $this->receive($order, '100');
        $this->assertSame('received', $order->fresh()->status);
    }

    public function test_receipt_is_not_cancelled_after_the_goods_have_left(): void
    {
        $item = $this->line('14', '100');
        $receipt = $this->bring($item, '100', '10');
        $this->move($item, 'ver', '1')->assertSessionHasNoErrors();
        $this->post(route('receipts.cancel', $receipt->id), ['reason' => 'x'])->assertSessionHasErrorsIn('cancel', ['reason']);
        $this->assertSame(2, StockMovement::count());

        $second = $this->bring($item, '50', '10');
        $this->move($item, 'techizatciya', '20', ['receipt_line_id' => $second->lines->sole()->id, 'reason' => 'Zay'])->assertSessionHasNoErrors();
        $this->post(route('receipts.cancel', $second->id), ['reason' => 'x'])->assertSessionHasErrorsIn('cancel', ['reason']);
        $this->assertNumbers(['129'], [$this->stock($item)->at('stock')]);
    }

    public function test_a_receipt_with_one_material_in_two_lines_is_not_cancelled_when_some_of_it_has_left(): void
    {
        $item = $this->line('14', '100');
        $order = $this->buy([[$this->decided($item, '10'), '10', '5'], [$this->decided($item, '10', ['excess_reason' => 'Bir də lazımdır']), '10', '5']]);
        $receipt = $this->receive($order, '10', '10');
        $this->move($item, 'ver', '5')->assertSessionHasNoErrors();
        $url = route('receipts.cancel', $receipt->id);
        // Each line alone could still go back.
        $this->post($url, ['reason' => 'x'])->assertSessionHasErrorsIn('cancel', ['reason' => "B01-014: anbarda cəmi 5 {$item->unit} qalıb. Əvvəlcə sonrakı əməliyyatları geri alın."]);
        $this->assertSame(3, StockMovement::count());
        $this->move($item, 'qaytar', '5')->assertSessionHasNoErrors();
        $this->post($url, ['reason' => 'x'])->assertSessionHasNoErrors();
        $this->assertNumbers(['0'], [$this->stock($item)->at('stock')]);
    }

    public function test_supplier_card_shows_only_visible_projects(): void
    {
        $order = $this->ordered($this->line('14', '100'), '100');
        $this->receive($order, '60');
        $this->switchTo('storekeeper')->get(route('suppliers.show', $this->supplier->id))->assertOk()->assertSee('Sifariş № 1')->assertSee('Qəbul, qaimə № Q-7');
        $this->project->members()->detach($this->people['storekeeper']);
        $this->switchTo('storekeeper')->get(route('suppliers.show', $this->supplier->id))->assertOk()->assertDontSee('Sifariş № 1')->assertDontSee('Q-7');
    }

    public function test_first_supplier_is_asked_for(): void
    {
        Supplier::query()->delete();
        $this->switchTo('buyer')->get(route('orders.create', $this->project->id))->assertRedirect(route('suppliers.create'));
        $this->assertSame([], Supply::received([]));
    }
}
