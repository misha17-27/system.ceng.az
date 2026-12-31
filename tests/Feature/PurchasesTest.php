<?php

namespace Tests\Feature;

use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\LogEntry;
use App\Models\MaterialRequest;
use App\Models\MaterialRequestLine;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\Receipt;
use App\Models\ReceiptLine;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Support\Supply\Supply;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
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

    public function test_a_late_order_stands_out_in_the_list_until_it_has_come(): void
    {
        $order = $this->ordered($this->line('14', '100'), '100');
        $order->forceFill(['expected_on' => $day = today()->format('Y-m-d')])->save();
        $row = fn () => explode('</a>', explode('Təchizatçıya sifarişlər</h2>', $this->switchTo('buyer')->get(route('purchases'))->assertOk()->getContent())[1])[0];
        $said = 'gözlənilir: '.today()->format('d.m.Y').'<span class="loss">, gecikir</span></span>';
        $this->assertStringNotContainsString('gecikir', $row());
        $this->travel(1)->days();
        $this->assertStringContainsString($said, $row());
        $this->receive($order, '60');
        $this->assertStringContainsString($said, $row());
        // What has come, or will not come any more, is not waited for.
        $this->receive($order, '40');
        $this->assertStringNotContainsString('gözlənilir', $row());
        $order->forceFill(['status' => 'cancelled'])->save();
        $this->assertStringNotContainsString('gözlənilir', $row());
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
            ->assertSeeInOrder(['Qismən qəbul edilib', 'data-l="Sifariş">100 m²', 'data-l="Gəlib">60 m²', 'data-l="Açıq qalıb"><span>40 m²'], false);
        $line = MaterialRequestLine::sole();
        $this->assertSame(['partial', 'partial'], [$line->status, $line->request->status]);

        // The next receipt offers exactly what is still open.
        $second = $this->startReceipt($order);
        $this->assertSame('40.0000', $second->lines->sole()->quantity);
        $this->postReceipt($second, ['40'])->assertSessionHasNoErrors();
        $this->assertSame(['received', 'done', 'done'], [$order->fresh()->status, $line->fresh()->status, $line->request->fresh()->status]);
        $this->assertNumbers(['100', '0'], [$this->need($item)->onHand, $this->need($item)->onWay]);
    }

    /** Two requests for one material are two lines of the order, and still one material to receive. */
    public function test_a_material_of_two_requests_is_counted_once(): void
    {
        [$roof, $paint] = [$this->line('14', '100'), $this->line('15', '100', more: ['name' => 'Boya'])];
        $lines = [$this->decided($roof, '10'), $this->decided($paint, '5'), $this->decided($roof, '20', ['excess_reason' => 'Başqa mərtəbə'])];
        $order = $this->buy(array_map(fn (MaterialRequestLine $line) => [$line, box($line->quantity), '3'], $lines));
        $this->assertSame(3, $order->lines()->count());
        $this->switchTo('storekeeper')->get(route('receipts.create', $this->project->id))->assertSee("Sifariş № {$order->number}")->assertSee('2 material')->assertDontSee('3 material');
    }

    public function test_buyer_takes_from_the_store_buys_or_splits(): void
    {
        $item = $this->line('14', '500');
        $this->bring($item, '40');
        $again = ['excess_reason' => 'Başqa mərtəbə'];
        [$all, $none, $split] = [$this->ask($item, '30'), $this->ask($item, '50', $again), $this->ask($item, '100', $again)];
        $this->switchTo('buyer')->get(route('purchases'))->assertOk()->assertSee('Anbarda 40 m² var');
        foreach ([[$all, '30'], [$none, '0'], [$split, '10']] as [$line, $fromStock]) {
            $this->decide($line, $fromStock)->assertSessionHasNoErrors();
        }
        $this->assertSame(['done', 'progress', 'partial'], [$all->fresh()->status, $none->fresh()->status, $split->fresh()->status]);
        $this->assertNumbers(['0', '50', '90'], [$all->fresh()->toBuy(), $none->fresh()->toBuy(), $split->fresh()->toBuy()]);
        $page = $this->get(route('purchases'))->assertSee('Qərar gözləyən material yoxdur');
        $this->assertSame(['50', '90'], $page->viewData('toBuy')->flatten()->map(fn ($line) => qty($line->left))->all());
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

    /** 100 m³ at 80 are ordered and 90 have come: the 10 that are still open are worth 800. What the supplier takes for the delivery is no material that is missing. */
    public function test_an_open_order_says_what_its_rest_is_worth(): void
    {
        $lines = [[$this->decided($this->line('1', '1000', 'UM', ['name' => 'Beton', 'unit' => 'm³']), '100'), '100', '80'], [$this->decided($this->line('14', '500'), '40'), '40', '12']];
        $order = $this->buy($lines, ['delivery_cost' => '150']);
        $page = fn (PurchaseOrder $order, string $who = 'buyer') => $this->said($this->switchTo($who)->get(route('orders.show', $order->id))->assertOk());
        $this->assertStringContainsString('Cəmi 8 630,00 AZN Hələ gəlməyib 8 480,00 AZN', $page($order));
        $this->receive($order, '90', '40');
        foreach (['buyer', 'finance', 'director', 'pricer'] as $who) {
            $this->assertStringContainsString('Cəmi 8 630,00 AZN Hələ gəlməyib 800,00 AZN', $said = $page($order, $who));
            $this->assertStringContainsString('100 m³ 90 m³ 10 m³ 800,00 AZN 80,00 8 000,00', $said);
            // All of this one is here, and nothing is worth nothing.
            $this->assertStringContainsString('40 m² 40 m² 0 m² 12,00 480,00', $said);
        }
        // Whoever sees no prices of orders counts the goods and nothing else.
        foreach (['manager', 'storekeeper'] as $who) {
            $this->assertStringContainsString('100 m³ 90 m³ 10 m³', $page($order, $who));
            $this->get(route('orders.show', $order->id))->assertDontSee('800,00')->assertDontSee('Hələ gəlməyib');
        }

        // Nothing is waited for any more, for one reason or another.
        $this->receive($order, '10');
        $this->assertStringContainsString('Qəbul edilib', $page($order));
        $this->assertStringNotContainsString('Hələ gəlməyib', $page($order));
        $order = $this->ordered($this->line('15', '100'), '20');
        $this->assertStringContainsString('Hələ gəlməyib 200,00 AZN', $page($order));
        $this->post(route('orders.cancel', $order->id), ['reason' => 'Bahadır'])->assertSessionHasNoErrors();
        $this->assertStringNotContainsString('Hələ gəlməyib', $page($order));
        // Nobody has placed it, and in a closed project nobody will.
        $order = $this->buy([[MaterialRequestLine::latest('id')->first(), '20', '10']], ['action' => 'draft']);
        $this->closeProject();
        $this->assertStringContainsString('Qaralama', $page($order));
        $this->assertStringNotContainsString('Hələ gəlməyib', $page($order));
    }

    public function test_rest_of_an_order_is_rounded_line_by_line_and_says_what_is_not_known(): void
    {
        $lines = array_map(fn (string $seq) => $this->decided($this->line($seq, '100'), '10'), ['14', '15', '16', '17']);
        $rest = fn (PurchaseOrder $order) => preg_match('/Hələ gəlməyib (.*?) Kod Material/u', $this->said($this->switchTo('buyer')->get(route('orders.show', $order->id))->assertOk()), $found) ? $found[1] : null;
        // 3 × 0,335 = 1,005, so 1,01 twice. That more has come of the third than was ordered makes the others no cheaper.
        $order = $this->buy([[$lines[0], '10', '0,335'], [$lines[1], '10', '0,335'], [$lines[2], '10', '50']]);
        $this->postReceipt($this->startReceipt($order), ['7', '7', '12'], ['confirm_over' => 1])->assertSessionHasNoErrors();
        $this->assertSame('2,02 AZN', $rest($order));

        $order = $this->buy([[$lines[3], '6', '10'], [$this->decided($this->line('18', '100'), '5'), '5', ''], [$this->decided($this->line('19', '100'), '5'), '5', '0']]);
        $this->assertSame('60,00 AZN natamam: bəzi qiymətlər məlum deyil', $rest($order));
        // Only what still has to come matters: the one without a price is here, and then it is the only one that is not.
        $this->receive($order, '2', '5');
        $this->assertSame('40,00 AZN', $rest($order));
        $order = $this->buy([[$lines[3], '4', '10'], [$this->decided($this->line('20', '100'), '5'), '5', '']]);
        $this->receive($order, '4', '1');
        $this->assertSame('məlum deyil', $rest($order));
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

    public function test_price_in_a_line_without_a_tick_does_not_disappear(): void
    {
        [$one, $two] = [$this->decided($this->line('14', '100'), '10'), $this->decided($this->line('15', '100'), '20')];
        $form = fn (string $price, string $action) => $this->orderForm([[$one, '10', '12']], ['lines' => [$two->id => ['quantity' => '20', 'price' => $price]], 'action' => $action]);
        $text = 'Qiymət yazmısınız, amma materialı seçməmisiniz. Onu seçin və ya qiyməti silin.';
        $this->switchTo('buyer')->followingRedirects()->from(route('orders.create', $this->project->id))->post(route('orders.store', $this->project->id), $form('7,5', 'place'))->assertSee($text)->assertSee('value="7,5"', false);
        $this->assertSame(0, PurchaseOrder::count());
        // A line leaves a draft without its tick. The price that it was saved with stands in the box then, and nobody has typed it now.
        $order = $this->buy([[$one, '10', '12'], [$two, '20', '7,5']], ['action' => 'draft']);
        $save = fn (string $price, string $action) => $this->put(route('orders.update', $order->id), [...$form($price, $action), 'version' => $this->versionOf(route('orders.show', $order->id))]);
        $save('8', 'draft')->assertSessionHasErrors(["lines.{$two->id}.price" => $text]);
        $this->assertSame(2, $order->lines()->count());
        $save('7,5', 'draft')->assertSessionHas('success');
        $this->assertSame([$one->id], $order->lines()->pluck('request_line_id')->all());
        // Without a price nothing is said: the quantity is there from the beginning.
        $save('', 'place')->assertSessionHas('success', 'Təchizatçıya sifariş verildi.');
    }

    /** Materials and prices of a placed order do not change any more, but a supplier who is late names another day. */
    public function test_day_of_a_placed_order_can_be_moved(): void
    {
        $item = $this->line('14', '500');
        $day = fn (int $later, string $format = 'Y-m-d') => today()->addDays($later)->format($format);
        $order = $this->buy([[$this->decided($item, '100'), '100', '10']], ['expected_on' => $day(1)]);
        $url = route('orders.show', $order->id);
        $move = fn (?string $day, ?string $version) => $this->from($url)->post(route('orders.expect', $order->id), ['expected_on' => $day, 'version' => $version]);
        $seen = $this->switchTo('buyer')->versionOf($url);
        $this->get($url)->assertSee('Təchizatçı başqa tarix deyib?')->assertSee('Yeni tarixi saxla');
        $move(null, $seen)->assertSessionHasErrors('expected_on');
        $move($day(-1), $seen)->assertSessionHasErrors(['expected_on' => 'Bu tarix keçib. Bugünkü və ya sonrakı tarixi seçin.']);
        $move($day(20), $seen)->assertRedirect($url)->assertSessionHas('success', 'Yeni gəlmə tarixi saxlanıldı.');
        $this->assertDatabaseHas('log_entries', ['text' => "Təchizatçıya sifariş № 1: gəlmə tarixi {$day(1, 'd.m.Y')}, yeni tarix {$day(20, 'd.m.Y')}", 'project_id' => $this->project->id]);
        // The second press changes nothing, and a colleague with the old page does not overwrite the new day unseen.
        $move($day(20), $seen)->assertSessionHas('success');
        $this->assertSame(1, LogEntry::where('text', 'like', '%yeni tarix%')->count());
        $this->switchTo('director');
        $this->followingRedirects()->from($url)->post(route('orders.expect', $order->id), ['expected_on' => $day(30), 'version' => $seen])->assertSee('Siz yazarkən başqa əməkdaş bu məlumatı dəyişib.')->assertSee("value=\"{$day(30)}\"", false);
        $this->assertSame($day(20), $order->fresh()->expected_on->format('Y-m-d'));
        // An order without a day gets one.
        $late = $this->ordered($item, '50');
        $url = route('orders.show', $late->id);
        $this->get($url)->assertSee('Nə vaxt gələcək?')->assertDontSee('Təchizatçı başqa tarix deyib?');
        $this->post(route('orders.expect', $late->id), ['expected_on' => $day(5), 'version' => $version = $this->versionOf($url)])->assertSessionHas('success');
        $this->assertDatabaseHas('log_entries', ['text' => "Təchizatçıya sifariş № 2: gəlmə tarixi yazılmayıb, yeni tarix {$day(5, 'd.m.Y')}"]);
        // Those who only see the order have no such form, and nobody has it when everything is here.
        foreach (['manager', 'storekeeper', 'finance'] as $role) {
            $this->switchTo($role)->get($url)->assertOk()->assertDontSee('Yeni tarixi saxla');
        }
        $this->receive($late, '50');
        $this->switchTo('buyer')->get($url)->assertDontSee('Yeni tarixi saxla');
        $this->post(route('orders.expect', $late->id), ['expected_on' => $day(9), 'version' => $version])->assertSessionHasErrors(['project' => 'Bu sifariş artıq bağlanıb.']);
        $this->assertSame($day(5), $late->fresh()->expected_on->format('Y-m-d'));
    }

    /** Whoever has placed the order alone and has no button to receive it must not be left standing there. */
    public function test_open_order_says_who_receives_the_goods(): void
    {
        $order = $this->ordered($this->line('14', '100'), '100');
        $url = route('orders.show', $order->id);
        [$text, $nobody, $button] = ['Gələn materialı anbardar qəbul edir.', 'Layihədə anbardar yoxdur: şirkət rəhbəri və ya administrator “Əməkdaşlar” bölməsində bu rolu verir.', 'Material gəlib, qəbul et'];
        foreach (['director', 'manager', 'buyer', 'finance'] as $role) {
            $this->switchTo($role)->get($url)->assertOk()->assertSee($text)->assertDontSee($nobody)->assertDontSee($button);
        }
        $keepers = [$this->people['storekeeper']->id, $this->people['pricer']->id];
        $this->project->members()->detach($keepers);
        foreach (['director', 'manager', 'buyer', 'finance'] as $role) {
            $this->switchTo($role)->get($url)->assertOk()->assertSee("{$text} {$nobody}");
        }
        $this->project->members()->attach($keepers);
        $this->switchTo('storekeeper')->get($url)->assertOk()->assertSee($button)->assertDontSee($text);
        $this->receive($order, '100');
        $this->switchTo('director')->get($url)->assertOk()->assertDontSee($text);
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

    /** The order is closed to the foreman and only shown to the manager: telling them to cancel it leads nowhere. */
    public function test_who_may_not_cancel_the_order_is_told_who_may(): void
    {
        $this->ordered($this->line('14', '100'), '100');
        $url = route('requests.cancel', MaterialRequestLine::sole()->request_id);
        $says = fn (string $role, string $text) => $this->switchTo($role)->post($url, ['reason' => 'x'])->assertSessionHasErrorsIn('cancel', ['reason' => "Material artıq təchizatçıya sifariş olunub (№ 1). {$text}"]);
        $says('foreman', 'Həmin sifarişi yalnız satınalma mütəxəssisi və ya şirkət rəhbəri ləğv edə bilər, ona müraciət edin.');
        $says('manager', 'Həmin sifarişi yalnız satınalma mütəxəssisi və ya şirkət rəhbəri ləğv edə bilər, ona müraciət edin.');
        $says('buyer', 'Əvvəlcə həmin sifarişi ləğv edin.');
        $says('director', 'Əvvəlcə həmin sifarişi ləğv edin.');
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

    private function addTo(Receipt $receipt, EstimateLine|ExtraMaterial $item, string $quantity, array $more = []): TestResponse
    {
        return $this->post(route('receipts.line', $receipt->id), ['movqe' => $item->ref(), 'quantity' => $quantity, 'form_key' => $this->key(), ...$more])->assertRedirect(route('receipts.show', $receipt->id));
    }

    /** Ordinary as soon as every building is ordered by itself. */
    public function test_one_waybill_brings_the_goods_of_two_orders(): void
    {
        [$one, $two] = [$this->line('14', '500'), $this->line('14', '300', 'B02')];
        [$first, $second] = [$this->ordered($one, '100', '12'), $this->ordered($two, '30', '13,57')];
        $status = fn () => [$first->fresh()->status, $second->fresh()->status];
        $receipt = $this->startReceipt($first);
        $this->addTo($receipt, $two, '40');
        [$page, $line] = [route('receipts.show', $receipt->id), $receipt->lines()->get()->last()];
        $draft = $this->said($this->get($page));
        $this->assertStringContainsString('Dam işləri Təchizatçıya sifariş № 2 30 m²', $draft);
        $this->assertStringNotContainsString('13,57', $draft);
        $this->postReceipt($receipt, ['100', '40'])->assertSessionHasErrors(["lines.{$line->id}.quantity" => 'Sifarişdə 30 m² qalıb, siz 40 yazmısınız.', 'over']);
        $this->postReceipt($receipt, ['60', '30'])->assertSessionHas('success');

        // Plan 300, and 30 are here: 270 are left to buy, not 240.
        $this->assertNumbers(['30', '0', '270', '407.1'], [$this->need($two)->onHand, $this->need($two)->onWay, $this->need($two)->toBuy(), $this->stock($two)->value()]);
        $this->assertSame(['partial', 'received', 'done'], [...$status(), $second->lines->sole()->requestLine->status]);
        $posted = $this->get($page)->assertSee(route('orders.show', $first->id))->assertSee(route('orders.show', $second->id));
        $this->assertStringContainsString('Dam işləri Təchizatçıya sifariş № 2 30 m²', $this->said($posted));
        foreach ([$first, $second] as $order) {
            $this->get(route('orders.show', $order->id))->assertSee($page);
        }
        $this->switchTo('foreman')->get($page)->assertOk()->assertDontSee('ifariş №');

        // One line is turned back, then the rest: only the order that it is about waits again.
        $back = fn (string $url) => $this->switchTo('storekeeper')->post($url, ['reason' => 'Səhv'])->assertSessionHasNoErrors();
        $back(route('stock.reverse', $line->fresh()->movement->id));
        $this->assertSame(['partial', 'ordered'], $status());
        $back(route('receipts.cancel', $receipt->id));
        $this->assertSame(['ordered', 'ordered'], $status());
        $this->assertNumbers(['0', '30', '270'], [$this->need($two)->onHand, $this->need($two)->onWay, $this->need($two)->toBuy()]);
    }

    public function test_goods_received_without_an_order_find_theirs(): void
    {
        $item = $this->line('14', '500');
        $order = $this->ordered($item, '100', '12');
        $supplier = $this->supplier;
        // What somebody else has brought is not what this order waits for.
        $this->supplier = Supplier::create(['name' => 'Başqa MMC']);
        $this->bring($item, '20', '9');
        $this->assertSame('ordered', $order->fresh()->status);

        $this->supplier = $supplier;
        $receipt = $this->startReceipt(null);
        $this->addTo($receipt, $item, '60');
        $this->postReceipt($receipt, ['60'])->assertSessionHas('success');
        // A price that somebody has typed is not replaced by the price of the order.
        $this->bring($item, '40', '15');
        $this->assertSame(['received', '12.0000', '15.0000'], [$order->fresh()->status, ...ReceiptLine::where('order_line_id', $order->lines->sole()->id)->orderBy('id')->pluck('price')->all()]);
        $this->assertNumbers(['120', '0', '380'], [$this->need($item)->onHand, $this->need($item)->onWay, $this->need($item)->toBuy()]);
    }

    public function test_confirmed_surplus_goes_to_the_other_orders_of_the_supplier(): void
    {
        $item = $this->line('14', '500');
        $order = fn (string $quantity, string $price, int $days) => $this->buy([[$this->decided($item, $quantity), $quantity, $price]], ['expected_on' => today()->addDays($days)->format('Y-m-d')]);
        $orders = [$order('100', '12', 1), $order('50', '13', 20), $order('40', '14', 5)];
        $receipt = $this->startReceipt($orders[0]);
        // The question stays: it may as well be a slip of the finger.
        $this->postReceipt($receipt, ['160'])->assertSessionHasErrors('over');
        $this->assertSame(1, $receipt->lines()->count());
        $this->postReceipt($receipt, ['160'], ['confirm_over' => 1])->assertSessionHas('success');
        // After its own order the one that was promised first.
        $this->assertSame(['100.0000 × 12.0000', '20.0000 × 13.0000', '40.0000 × 14.0000'], ReceiptLine::orderBy('order_line_id')->get()->map(fn (ReceiptLine $line) => "{$line->quantity} × {$line->price}")->all());
        $this->assertSame(['received', 'partial', 'received'], array_map(fn (PurchaseOrder $one) => $one->fresh()->status, $orders));
        $this->assertNumbers(['160', '30', '310', '2020'], [$this->need($item)->onHand, $this->need($item)->onWay, $this->need($item)->toBuy(), $this->stock($item)->value()]);
    }

    /** The first order still waits, but for something else. What comes under its name belongs wholly to the second one. */
    public function test_goods_that_their_order_has_already_go_to_the_next_one(): void
    {
        [$roof, $wood] = [$this->line('14', '500'), $this->line('15', '500')];
        $first = $this->buy([[$this->decided($roof, '100'), '100', '12'], [$this->decided($wood, '10'), '10', '5']]);
        $this->receive($first, '100', '');
        $second = $this->ordered($roof, '80', '13');
        $receipt = $this->startReceipt($first);
        $this->postReceipt($receipt, ['80', ''], ['confirm_over' => 1])->assertSessionHas('success');
        $line = $receipt->lines()->sole();
        $this->assertSame(['80.0000', '13.0000', $second->lines->sole()->id], [$line->quantity, $line->price, $line->order_line_id]);
        $this->assertSame(['partial', 'received'], [$first->fresh()->status, $second->fresh()->status]);
        $this->assertNumbers(['180', '0', '320'], [$this->need($roof)->onHand, $this->need($roof)->onWay, $this->need($roof)->toBuy()]);
    }

    /** Somebody has added the line of the second order and then typed everything into the first one. */
    public function test_empty_line_does_not_hold_its_order(): void
    {
        $item = $this->line('14', '500');
        [$first, $second] = [$this->ordered($item, '100', '12'), $this->ordered($item, '50', '13')];
        $receipt = $this->startReceipt($first);
        $this->addTo($receipt, $item, '1');
        $this->postReceipt($receipt, ['150', ''], ['confirm_over' => 1])->assertSessionHas('success');
        $this->assertSame(['received', 'received'], [$first->fresh()->status, $second->fresh()->status]);
        $this->assertNumbers(['150', '0', '350'], [$this->need($item)->onHand, $this->need($item)->onWay, $this->need($item)->toBuy()]);
    }

    public function test_line_of_an_order_that_was_closed_is_added_anew(): void
    {
        [$one, $two] = [$this->line('14', '500'), $this->line('14', '300', 'B02')];
        [$first, $second] = [$this->ordered($one, '100'), $this->ordered($two, '30')];
        foreach (['empty', 'full'] as $name) {
            $drafts[$name] = $this->startReceipt($first);
            $this->addTo($drafts[$name], $two, '30');
        }
        $this->switchTo('buyer')->post(route('orders.cancel', $second->id), ['reason' => 'Gecikir'])->assertSessionHasNoErrors();
        $this->switchTo('storekeeper')->postReceipt($drafts['empty'], ['60', ''])->assertSessionHas('success');
        $this->postReceipt($drafts['full'], ['40', '30'])->assertSessionHasErrors(['lines' => 'B02-014: sifariş № 2 artıq bağlanıb. Material həqiqətən gəlibsə, bu sətri silin və materialı yenidən əlavə edin.']);
        $this->post(route('receipts.save', $drafts['full']->id), ['action' => 'remove-'.$drafts['full']->lines()->get()->last()->id])->assertSessionHasNoErrors();
        $this->addTo($drafts['full'], $two, '30');
        $this->postReceipt($drafts['full'], ['40', '30'])->assertSessionHas('success');
        $this->assertSame(['received', 'cancelled'], [$first->fresh()->status, $second->fresh()->status]);
        $this->assertNumbers(['100', '30'], [$this->stock($one)->onHand(), $this->stock($two)->onHand()]);
    }

    /** What was ordered has been compared with the estimate already. What comes without an order has not. */
    public function test_more_than_the_estimate_needs_must_be_confirmed(): void
    {
        $item = $this->line('14', '100');
        $receipt = $this->startReceipt(null);
        $form = $this->said($this->get(route('receipts.line', [$receipt->id, 'movqe' => $item->ref()]))->assertOk());
        $this->assertStringContainsString('Smeta üzrə 100 m² İstifadə olunub 0 m² Qalan ehtiyac 100 m² Mövcuddur 0 m² Yoldadır 0 m² Artıq sifarişlərdə 0 m² Alınmalıdır 100 m²', $form);
        $this->assertStringNotContainsString('AZN', $form);
        $this->addTo($receipt, $item, '60');
        $this->addTo($receipt, $item, '60');
        $page = route('receipts.show', $receipt->id);
        $this->get($page)->assertDontSee('confirm_over', false);
        // Each of the two lines alone would be right.
        [$first, $last] = $receipt->lines()->pluck('id')->all();
        $this->postReceipt($receipt, ['60', '60'])->assertSessionHasErrors(["lines.{$last}.quantity" => 'Smeta üzrə daha 100 m² lazımdır, siz 120 yazmısınız.', 'over' => 'Lazım olandan çox yazılıb. Miqdarı düzəldin və ya aşağıda təsdiq edin.'])->assertSessionDoesntHaveErrors("lines.{$first}.quantity");
        $this->assertNull($receipt->fresh()->posted_at);
        $this->from($page)->followingRedirects()->postReceipt($receipt, ['60', '61'])->assertSee('name="confirm_over"', false)->assertSee('Bəli, miqdar düzdür, bu qədər gəlib')->assertSee('value="61"', false);
        $this->postReceipt($receipt, ['60', '40'])->assertSessionHas('success');
        // What the customer brings is in the way just the same.
        $gift = $this->startReceipt(null, 'customer');
        $this->addTo($gift, $item, '5');
        $this->postReceipt($gift, ['5'])->assertSessionHasErrors(['over', 'lines.'.$gift->lines()->sole()->id.'.quantity' => 'Smeta üzrə daha 0 m² lazımdır, siz 5 yazmısınız.']);
        $this->postReceipt($gift, ['5'], ['confirm_over' => 1])->assertSessionHas('success');
        $this->assertNumbers(['105', '-5'], [$this->need($item)->onHand, $this->need($item)->toBuy()]);
    }

    public function test_question_names_what_is_still_on_its_way(): void
    {
        $item = $this->line('14', '100');
        $this->ordered($item, '100');
        $this->supplier = Supplier::create(['name' => 'Başqa MMC']);
        $receipt = $this->startReceipt(null);
        $this->addTo($receipt, $item, '100');
        $line = $receipt->lines()->sole();
        $this->postReceipt($receipt, ['100'])->assertSessionHasErrors(["lines.{$line->id}.quantity" => 'Smeta üzrə daha 0 m² lazımdır (100 m² yoldadır), siz 100 yazmısınız.']);
        // The same goods from the supplier who has promised them are no surplus, even when his waybill has them in two rows.
        $this->supplier = Supplier::where('name', 'Metal MMC')->sole();
        $receipt = $this->startReceipt(null);
        $this->addTo($receipt, $item, '60');
        $this->addTo($receipt, $item, '40');
        $last = $receipt->lines()->pluck('id')->last();
        $this->postReceipt($receipt, ['60', '41'])->assertSessionHasErrors(["lines.{$last}.quantity" => 'Smeta üzrə daha 100 m² lazımdır, siz 101 yazmısınız.']);
        $this->postReceipt($receipt, ['60', '40'])->assertSessionHas('success');
        $this->assertSame('received', PurchaseOrder::sole()->status);
        // Of a material outside the estimate nobody has said how much is needed, so there is nothing to ask.
        $extra = ExtraMaterial::create(['project_id' => $this->project->id, 'site_id' => $item->site_id, 'name' => 'Vint', 'unit' => 'ədəd', 'reason' => 'Bərkitmə', 'user_id' => $this->people['pricer']->id]);
        $this->bring($extra, '1000');
        $this->assertNumbers(['1000'], [$this->stock($extra)->onHand()]);
    }

    /** Two suppliers, two materials, orders and receipts as they come, some of them turned back. */
    public function test_no_order_waits_for_what_its_supplier_has_brought(): void
    {
        mt_srand(7);
        $items = [$this->line('14', '9000'), $this->line('15', '9000')];
        $suppliers = [$this->supplier, Supplier::create(['name' => 'Başqa MMC'])];
        $one = fn (Collection|array $list) => $list[mt_rand(0, count($list) - 1)];
        for ($step = 1; $step <= 40; $step++) {
            $this->supplier = $one($suppliers);
            $open = PurchaseOrder::whereIn('status', PurchaseOrder::OPEN)->where('supplier_id', $this->supplier->id)->orderBy('id')->get();
            if ($open->isEmpty() || mt_rand(0, 2) === 0) {
                $this->buy(array_map(fn (EstimateLine $item) => [$this->decided($item, '60'), '60', (string) mt_rand(5, 20)], mt_rand(0, 1) ? $items : [$one($items)]));

                continue;
            }
            $receipt = $this->startReceipt(mt_rand(0, 2) ? $one($open) : null);
            foreach (range(1, mt_rand(1, 2)) as $_) {
                $this->addTo($receipt, $one($items), '10');
            }
            $this->postReceipt($receipt, [(string) mt_rand(1, 150), ...$receipt->lines()->get()->map(fn () => $one(['', (string) mt_rand(1, 150)]))], ['confirm_over' => 1])->assertSessionHas('success');
            foreach ($receipt->lines()->with('orderLine')->get() as $line) {
                $waits = Supply::arriving($this->project->id, [$line->ref()])->contains(fn (object $order) => $order->supplier_id === $this->supplier->id && $order->left->isPositive());
                $isSurplus = ! $line->orderLine || Supply::received([$line->order_line_id])[$line->order_line_id]->isGreaterThan($line->orderLine->quantity);
                $this->assertFalse($waits && $isSurplus, "Step {$step}: {$line->quantity} of {$line->ref()} is too much, and another order waits for it.");
            }
            if (mt_rand(0, 3) === 0) {
                $this->post(route('receipts.cancel', $receipt->id), ['reason' => 'Səhv'])->assertSessionHas('success');
            }
        }
        foreach (PurchaseOrder::with('lines')->get() as $order) {
            $came = Supply::received($order->lines->modelKeys());
            $full = $order->lines->every(fn (PurchaseOrderLine $line) => ($came[$line->id] ?? BigDecimal::zero())->isGreaterThanOrEqualTo($line->quantity));
            $this->assertSame($full ? 'received' : ($came ? 'partial' : 'ordered'), $order->status, $order->title());
        }
        // Whatever has been split, nothing was lost on the way to the store.
        $this->assertSame(0, StockMovement::where('quantity', '<=', 0)->count());
        foreach (StockMovement::with('receiptLine')->whereNull('reverses_id')->get() as $movement) {
            $this->assertSame($movement->quantity, $movement->receiptLine->quantity);
        }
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
        foreach (['0', '-1', 'x'] as $odd) {
            $this->get(route('purchases', ['sehife' => $odd]))->assertOk();
        }
        $this->get(route('purchases', ['sehife' => '999999999999999999999']))->assertRedirect(route('purchases'));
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

    /** "Back" is the only way to correct the supplier of a draft. */
    public function test_a_corrected_supplier_does_not_close_the_order_of_the_former_one(): void
    {
        $item = $this->line('14', '500');
        $order = $this->ordered($item, '100', '12');
        $other = Supplier::create(['name' => 'Başqa MMC']);
        $form = ['source' => 'company', 'supplier_id' => $this->supplier->id, 'waybill_number' => 'Q-1', 'received_on' => today()->format('Y-m-d'), 'form_key' => $this->key()];
        $this->switchTo('storekeeper')->post(route('receipts.create', $this->project->id), $form)->assertSessionHasNoErrors();
        $receipt = Receipt::sole();
        $this->addTo($receipt, $item, '100');
        // The wrong supplier was chosen: back to the first page, the right one, and on.
        $this->post(route('receipts.create', $this->project->id), [...$form, 'supplier_id' => $other->id])->assertSessionHasNoErrors();
        $this->assertSame($other->id, $receipt->refresh()->supplier_id);
        $this->postReceipt($receipt, ['100'], ['confirm_over' => 1])->assertSessionHas('success');
        $line = $receipt->lines()->sole();
        $this->assertSame(['ordered', null, null], [$order->fresh()->status, $line->order_line_id, $line->price]);
    }

    /** One waybill about many orders is ordinary as soon as every building is ordered by itself. */
    public function test_posting_and_cancelling_ask_the_database_equally_often_however_many_orders_the_waybill_is_about(): void
    {
        // Every line has a movement of its own, and every order a state of its own, so only the questions are counted.
        $asked = function (string $url, array $form): int {
            DB::enableQueryLog();
            DB::flushQueryLog();
            $this->post($url, $form)->assertSessionHas('success');
            DB::disableQueryLog();

            return count(array_filter(DB::getQueryLog(), fn (array $query) => str_starts_with($query['query'], 'select')));
        };
        $receipts = $posting = $cancelling = [];
        foreach ([2, 8] as $many) {
            $items = array_map(fn (int $n) => $this->line((string) (100 * $many + $n), '100'), range(1, $many));
            $orders = array_map(fn (EstimateLine $item) => $this->ordered($item, '10', '5'), $items);
            $receipts[] = $receipt = $this->startReceipt($orders[0]);
            foreach (array_slice($items, 1) as $item) {
                $this->addTo($receipt, $item, '10');
            }
            $posting[] = $asked(route('receipts.save', $receipt->id), ['action' => 'post', 'lines' => $receipt->lines()->get()->mapWithKeys(fn (ReceiptLine $line) => [$line->id => ['quantity' => '10']])->all()]);
        }
        foreach ($receipts as $receipt) {
            $cancelling[] = $asked(route('receipts.cancel', $receipt->id), ['reason' => 'Səhv']);
        }
        $this->assertSame([$posting[0], $cancelling[0]], [$posting[1], $cancelling[1]]);
    }

    /** One line of the waybill has closed two orders, and so there are two lines in the receipt. */
    public function test_a_receipt_names_as_many_materials_as_have_come(): void
    {
        $item = $this->line('14', '500');
        $orders = [$this->ordered($item, '100', '12'), $this->ordered($item, '50', '13')];
        $receipt = $this->startReceipt($orders[0]);
        $this->postReceipt($receipt, ['150'], ['confirm_over' => 1])->assertSessionHas('success');
        $this->assertSame(['received', 'received'], array_map(fn (PurchaseOrder $order) => $order->fresh()->status, $orders));
        $this->get(route('stock', $this->project->id))->assertSee('1 material')->assertDontSee('2 material');
    }

    /** One line of a waybill has closed two orders with two prices. */
    public function test_two_parts_of_one_delivery_can_be_told_apart_when_they_go_back(): void
    {
        $item = $this->line('14', '500');
        $order = $this->ordered($item, '50', '12');
        $this->ordered($item, '50', '13');
        $receipt = $this->startReceipt($order);
        $this->postReceipt($receipt, ['100'], ['confirm_over' => 1])->assertSessionHas('success');
        $page = $this->get(route('stock.move', [$this->project->id, $item->ref(), 'techizatciya']))->assertOk()->getContent();
        preg_match('/<select[^>]*name="receipt_line_id".*?<\/select>/s', $page, $select);
        preg_match_all('/<option[^>]*>(.*?)<\/option>/s', $select[0], $options);
        $this->assertCount(2, $options[1]);
        $this->assertCount(2, array_unique($options[1]), implode(' | ', $options[1]));
    }
}
