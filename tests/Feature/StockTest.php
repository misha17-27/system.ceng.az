<?php

namespace Tests\Feature;

use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\LogEntry;
use App\Models\StockMovement;
use App\Support\Supply\Supply;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\BuildsProject;
use Tests\TestCase;

/** Step 2c: balances and movements. */
class StockTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildProject();
    }

    public function test_41_of_40_are_refused_and_the_balance_stays(): void
    {
        $item = $this->line('14', '100');
        $this->bring($item, '40');
        $url = route('stock.move', [$this->project->id, $item->ref(), 'ver']);
        $this->move($item, 'ver', '41')->assertSessionHasErrors(['quantity' => 'Anbarda cəmi 40 m² var. Bundan çox yazmaq olmaz.']);
        $this->from($url)->followingRedirects()->move($item, 'ver', '41')->assertSee('Anbarda cəmi 40 m² var.')->assertSee('value="41"', false)->assertSee('value="Usta Əli"', false);
        $this->assertNumbers(['40', '0'], [$this->stock($item)->at('stock'), $this->stock($item)->at('site')]);
        $this->assertSame(1, StockMovement::count());
        $this->move($item, 'ver', '40')->assertSessionHasNoErrors();
        $this->assertNumbers(['0', '40'], [$this->stock($item)->at('stock'), $this->stock($item)->at('site')]);
        $this->get($url)->assertRedirect(route('stock.item', [$this->project->id, $item->ref()]));
    }

    public function test_100_own_and_20_from_the_customer(): void
    {
        $item = $this->line('14', '500');
        $this->bring($item, '100', '9');
        $this->bring($item, '20', source: 'customer');
        $stock = $this->stock($item);
        // The customer's material is in the balance, but it costs nothing and no supplier is owed for it.
        $this->assertNumbers(['120', '100', '20', '900', '9'], [$stock->onHand(), $stock->onHand('company'), $stock->onHand('customer'), $stock->value(), $stock->averagePrice()]);
        $this->assertDatabaseHas('receipts', ['source' => 'customer', 'supplier_id' => null]);
        $this->assertDatabaseHas('stock_movements', ['owner' => 'customer', 'unit_price' => null]);
        $this->switchTo('director')->get(route('stock', $this->project->id))->assertSee('data-l="Qalıq"><strong>120 m²', false)->assertSee('O cümlədən sifarişçinin materialı: 20 m²')->assertSee('900,00 AZN')->assertDontSee('Natamam');
        // It is not returned to a supplier either.
        $this->move($item, 'techizatciya', '1', ['owner' => 'customer', 'receipt_line_id' => 1, 'reason' => 'x'])->assertSessionHasErrors('owner');
    }

    /** The database is asked how much there is first, and then what it has cost. */
    public function test_what_arrives_while_the_stock_is_counted_does_not_break_the_page(): void
    {
        $this->bring($this->line('14', '100'), '40', '9');
        $new = $this->line('15', '100');
        $this->meanwhile(fn () => StockMovement::sole()->replicate()->forceFill(['estimate_line_id' => $new->id])->save(), 'select "estimate_line_id", "extra_material_id", "owner"');
        $this->switchTo('director')->get(route('stock', $this->project->id))->assertOk();
        $this->assertSame(2, StockMovement::count());
        $this->assertNumbers(['40', '360'], [$this->stock($new)->onHand(), $this->stock($new)->value()]);
    }

    public function test_own_and_customer_material_are_spent_separately(): void
    {
        $item = $this->line('14', '500');
        $this->bring($item, '100', '9');
        $this->bring($item, '20', source: 'customer');
        $this->move($item, 'ver', '21', ['owner' => 'customer'])->assertSessionHasErrors('quantity');
        $this->move($item, 'ver', '60')->assertSessionHasNoErrors();
        $this->move($item, 'ver', '10', ['owner' => 'customer'])->assertSessionHasNoErrors();
        $this->useOnSite($item, '60');
        $this->useOnSite($item, '10', 'customer');
        // Bought 900, spent 60 × 9 = 540, so 360 are left in 40 own bags; 50 bags in all.
        $stock = $this->stock($item);
        $this->assertNumbers(['70', '50', '40', '360'], [$stock->used(), $stock->onHand(), $stock->onHand('company'), $stock->value()]);
    }

    public function test_bought_100_at_12_and_used_60(): void
    {
        $item = $this->line('14', '500');
        $this->bring($item, '100', '12');
        $this->assertNumbers(['1200'], [$this->stock($item)->value()]);
        $this->move($item, 'ver', '60');
        // Handing out is not spending: the material is still ours.
        $this->assertNumbers(['1200', '0'], [$this->stock($item)->value(), $this->stock($item)->used()]);
        $this->useOnSite($item, '60');
        $this->assertNumbers(['480', '60'], [$this->stock($item)->value(), $this->stock($item)->used()]);
    }

    public function test_position_14_in_ten_buildings_does_not_mix(): void
    {
        foreach (range(1, 10) as $number) {
            $items[$number] = $this->line('14', '500', sprintf('B%02d', $number));
            $this->bring($items[$number], (string) ($number * 10));
        }
        $this->move($items[3], 'ver', '30')->assertSessionHasNoErrors();
        $this->move($items[3], 'ver', '1')->assertSessionHasErrors('quantity');
        $stock = Supply::stock($this->project->id);
        foreach ($items as $number => $item) {
            $this->assertNumbers([$number === 3 ? '0' : (string) ($number * 10), (string) ($number * 10)], [$stock[$item->ref()]->at('stock'), $stock[$item->ref()]->onHand()]);
            $this->assertSame($item->site_id, StockMovement::where('estimate_line_id', $item->id)->first()->site_id);
        }
        $only = $this->get(route('stock', [$this->project->id, 'bina' => 'B07']))->viewData('items');
        $this->assertSame(['B07-014'], $only->getCollection()->map->code()->values()->all());
        $this->get(route('stock', [$this->project->id, 'q' => 'b10-014']))->assertSee('100 m²')->assertDontSee('B01-014');
    }

    public function test_average_price_counts_only_known_prices(): void
    {
        $item = $this->line('14', '500');
        $this->bring($item, '100', '10');
        $this->bring($item, '50', '13');
        // (100 × 10 + 50 × 13) / 150 = 11
        $this->assertNumbers(['11', '1650'], [$this->stock($item)->averagePrice(), $this->stock($item)->value()]);
        $this->bring($item, '50');
        $this->assertNumbers(['11', '2200'], [$this->stock($item)->averagePrice(), $this->stock($item)->value()]);
        $this->switchTo('director')->get(route('stock.item', [$this->project->id, $item->ref()]))->assertSee('Bəzi qəbulların qiyməti məlum deyil');

        $unknown = $this->line('15', '500');
        $this->bring($unknown, '10');
        $this->assertNumbers(['unknown', 'unknown'], [$this->stock($unknown)->averagePrice(), $this->stock($unknown)->value()]);
        $this->switchTo('director')->get(route('stock', $this->project->id))->assertSee(azn('2200').' AZN')->assertSee('Natamam hesab: 1 materialın alış qiyməti məlum deyil');
    }

    /** The order says nine, and the invoice nine and a half with the installation in it: the price is what the invoice says, and as soon as somebody has said how much of it is installation, it is without that. */
    public function test_an_invoice_with_installation_says_what_the_goods_cost(): void
    {
        [$item, $other] = [$this->line('14', '500'), $this->line('15', '500')];
        $this->receive($this->ordered($item, '100', '9'), '100');
        $this->receive($this->ordered($other, '10', '7'), '10');
        $invoice = $this->invoice([[$item, '100', '9.5'], [$other, '10', '8']]);
        $worth = fn () => [$this->stock($item)->value(), $this->stock($other)->value()];
        $this->assertNumbers(['950', '80'], $worth());
        $row = $invoice->lines()->first();
        // As long as nobody knows how much of it is installation, all of it is goods.
        foreach ([null => ['950', '80'], '300' => ['650', '80'], '250.25' => ['699.75', '80']] as $amount => $expected) {
            $this->divide($row, (string) $amount ?: null, more: ['reason' => 'Dəqiqləşdi'])->assertSessionHasNoErrors();
            $this->assertNumbers($expected, $worth());
            $this->assertSame('1030.00', (string) $this->debt()->debt());
        }
        // There is none after all: the invoice is like any other again.
        $this->post(route('invoices.unsplit', [$invoice->id, $row->id]), ['reason' => 'Səhv yazılıb', 'version' => $this->versionOf(route('invoices.split', [$invoice->id, $row->id]))])->assertSessionHasNoErrors();
        $this->assertNumbers(['950', '80'], $worth());
    }

    /** 40 of the hundred are in the invoice, with 120 of installation: 40 × 6 and 60 × 9 of the order. What goes back to the supplier is first what no invoice has. */
    public function test_what_the_invoice_does_not_have_keeps_the_price_of_the_order(): void
    {
        $item = $this->line('14', '500');
        $receipt = $this->receive($this->ordered($item, '100', '9'), '100');
        $this->divide($this->invoice([[$item, '40', '9']])->lines()->sole(), '120')->assertSessionHasNoErrors();
        $this->assertNumbers(['780', '780'], [$this->stock($item)->value(), $this->stock($item)->boughtValue()]);
        $back = fn (string $quantity) => $this->move($item, 'techizatciya', $quantity, ['receipt_line_id' => $receipt->lines()->sole()->id, 'reason' => 'Qüsurlu'])->assertSessionHasNoErrors();
        $back('50');
        $this->assertNumbers(['330'], [$this->stock($item)->value()]);
        $back('30');
        $this->assertNumbers(['120'], [$this->stock($item)->value()]);
        $back('20');
        $this->assertNumbers(['0'], [$this->stock($item)->value()]);
    }

    /** 40 of the hundred went back before the invoice was written, and 180 of its 540 are installation: the sixty that are here have cost six each. */
    public function test_what_went_back_before_the_invoice_is_not_in_its_price(): void
    {
        $item = $this->line('14', '500');
        $receipt = $this->receive($this->ordered($item, '100', '9'), '100');
        $this->move($item, 'techizatciya', '40', ['receipt_line_id' => $receipt->lines()->sole()->id, 'reason' => 'Qüsurlu'])->assertSessionHasNoErrors();
        $this->divide($this->invoice([[$item, '60', '9']])->lines()->sole(), '180')->assertSessionHasNoErrors();
        $this->assertNumbers(['360'], [$this->stock($item)->value()]);
    }

    /** Goods that came without a price have it from any invoice, and from the part of the goods if there is installation in it. */
    public function test_goods_without_a_price_take_it_from_the_goods_of_the_invoice(): void
    {
        $item = $this->line('14', '500');
        $this->bring($item, '100');
        $this->assertNumbers(['unknown'], [$this->stock($item)->value()]);
        $invoice = $this->invoice([[$item, '100', '6']], ['total' => '900'], post: false);
        $this->addMontage($invoice, $item, '100', '3');
        $this->postInvoice($invoice)->assertSessionHasNoErrors();
        $this->assertNumbers(['600'], [$this->stock($item)->value()]);
        // Two deliveries of one position: one has a price of its own, the other waits for its invoice. That one is about both, and then its price counts for both.
        $this->receive($this->ordered($item, '10', '9'), '10');
        $this->bring($item, '10');
        $this->assertNumbers(['690', '6.2727'], [$this->stock($item)->boughtValue(), $this->stock($item)->averagePrice()]);
        $this->invoice([[$item, '20', '7']]);
        $this->assertNumbers(['740'], [$this->stock($item)->boughtValue()]);
    }

    /** That a material is bought dearer than it was planned is seen only where both prices stand together. */
    public function test_planned_purchase_price_stands_beside_the_average_one(): void
    {
        [$item, $unknown] = [$this->line('14', '100', more: ['purchase_price' => '11.1155']), $this->line('15', '100', more: ['purchase_price' => null])];
        $extra = ExtraMaterial::create(['project_id' => $this->project->id, 'site_id' => $item->site_id, 'name' => 'Vint', 'unit' => 'ədəd', 'reason' => 'Bərkitmə', 'user_id' => $this->people['pricer']->id]);
        $this->bring($extra, '10', '2');
        $this->receive($this->ordered($item, '60', '13.33'), '60');
        $page = fn (EstimateLine|ExtraMaterial $item) => $this->said($this->get(route('stock.item', [$this->project->id, $item->ref()]))->assertOk());
        foreach (['director', 'pricer'] as $role) {
            $this->switchTo($role);
            $this->assertStringContainsString('Orta alış qiyməti 13,33 AZN Planda alış qiyməti 11,1155 AZN', $page($item));
            $this->assertStringContainsString('Orta alış qiyməti məlum deyil Planda alış qiyməti məlum deyil', $page($unknown));
            // Nobody has planned what the estimate does not have.
            $this->assertStringContainsString('Orta alış qiyməti 2,00 AZN', $page($extra));
            $this->assertStringNotContainsString('Planda', $page($extra));
        }
        foreach (['manager', 'estimator', 'foreman', 'buyer', 'storekeeper', 'finance'] as $role) {
            $this->switchTo($role);
            $this->assertStringNotContainsString('Planda', $page($item));
            $this->assertStringNotContainsString('11,1155', $page($item));
        }
    }

    public function test_partly_known_price_is_said_on_the_stock_page(): void
    {
        $item = $this->line('14', '500');
        $this->bring($item, '100', '10');
        $url = route('stock', $this->project->id);
        $this->switchTo('director')->get($url)->assertDontSee('bəzi qəbullarının qiyməti məlum deyil');
        $this->bring($item, '50');
        $this->switchTo('director')->get($url)->assertSee('1 materialın bəzi qəbullarının qiyməti məlum deyil.');
        $this->switchTo('storekeeper')->get($url)->assertDontSee('qiyməti məlum');
        $this->move($item, 'silinme', '150', ['place' => 'stock', 'reason' => 'Yanğın', 'sure' => 1])->assertSessionHasNoErrors();
        $this->switchTo('director')->get($url)->assertDontSee('bəzi qəbullarının qiyməti məlum deyil');
    }

    public function test_store_with_no_known_price_has_no_value(): void
    {
        $page = route('stock', $this->project->id);
        $this->bring($this->line('15', '500'), '10');
        $this->switchTo('director')->get($page)->assertSee('məlum deyil')->assertDontSee('0,00 AZN');
        // What came for free is known to be worth nothing.
        $this->bring($this->line('14', '500'), '10', '0');
        $this->switchTo('director')->get($page)->assertSee('0,00 AZN')->assertSee('Natamam hesab: 1 materialın');
    }

    public function test_value_is_exact_to_the_qepik(): void
    {
        $item = $this->line('14', '500');
        $this->bring($item, '3', '0,3333');
        $this->bring($item, '7', '1,6667');
        // 0,9999 + 11,6669 = 12,6668
        $this->assertNumbers(['12.67', '1.2667'], [$this->stock($item)->value(), $this->stock($item)->averagePrice()]);

        $small = $this->line('15', '1');
        $this->bring($small, '0,1');
        $this->bring($small, '0,2');
        $this->assertNumbers(['0.3'], [$this->stock($small)->at('stock')]);
        $this->move($small, 'ver', '0,3')->assertSessionHasNoErrors();
        $this->assertNumbers(['0'], [$this->stock($small)->at('stock')]);
        $big = $this->line('16', '1');
        $this->bring($big, '9999999999,9999');
        $this->assertNumbers(['9999999999.9999'], [$this->stock($big)->at('stock')]);
        $this->move($big, 'ver', '10000000000')->assertSessionHasErrors(['quantity' => 'Rəqəm çox böyükdür.']);
    }

    public function test_every_movement_says_who_when_and_why(): void
    {
        $item = $this->line('14', '500');
        $receipt = $this->bring($item, '100', '10');
        $yesterday = today()->subDay();
        $this->move($item, 'ver', '60', ['happened_on' => $yesterday->format('Y-m-d'), 'reason' => 'İkinci mərtəbə'])->assertSessionHasNoErrors();
        $this->move($item, 'qaytar', '15', ['given_by' => 'Usta Əli', 'taken_by' => 'Anbardar'])->assertSessionHasNoErrors();
        $this->move($item, 'techizatciya', '5', ['receipt_line_id' => $receipt->lines->sole()->id, 'reason' => 'Zay çıxıb'])->assertSessionHasNoErrors();
        $this->move($item, 'silinme', '2', ['place' => 'site', 'reason' => 'Yağışda korlanıb', 'sure' => 1])->assertSessionHasNoErrors();
        $this->move($item, 'silinme', '1', ['place' => 'stock', 'reason' => 'İtib', 'sure' => 1])->assertSessionHasNoErrors();
        $rows = StockMovement::orderBy('id')->get()->map(fn ($row) => [$row->kind, $row->from_place, $row->to_place, qty($row->quantity)])->all();
        $this->assertSame([
            ['receipt', null, 'stock', '100'], ['issue', 'stock', 'site', '60'], ['return', 'site', 'stock', '15'],
            ['supplier_return', 'stock', null, '5'], ['write_off', 'site', null, '2'], ['write_off', 'stock', null, '1'],
        ], $rows);
        // In the store 100 − 60 + 15 − 5 − 1 = 49, on the site 60 − 15 − 2 = 43, worth 92 × 10.
        $this->assertNumbers(['49', '43', '920'], [$this->stock($item)->at('stock'), $this->stock($item)->at('site'), $this->stock($item)->value()]);
        $issue = StockMovement::where('kind', 'issue')->sole();
        $this->assertSame([$this->people['storekeeper']->id, 'Anbardar', 'Usta Əli', 'İkinci mərtəbə', $yesterday->format('Y-m-d'), $item->site_id], [$issue->user_id, $issue->given_by, $issue->taken_by, $issue->reason, $issue->happened_on->format('Y-m-d'), $issue->site_id]);
        $this->get(route('stock.item', [$this->project->id, $item->ref()]))->assertSee($yesterday->format('d.m.Y'))->assertSee('Verdi: Anbardar')->assertSee('Aldı: Usta Əli')->assertSee('Səbəb: Yağışda korlanıb')->assertSee('Anbar → Sahə');
        $this->assertTrue(LogEntry::where('text', 'Silindi: B01-014, 2 m². Səbəb: Yağışda korlanıb')->where('project_id', $this->project->id)->exists());
    }

    public function test_write_off_needs_a_reason_and_a_confirmation(): void
    {
        $item = $this->line('14', '500');
        $this->bring($item, '10');
        $this->move($item, 'silinme', '2', ['place' => 'stock', 'sure' => 1])->assertSessionHasErrors(['reason' => 'Səbəbi yazın.']);
        $this->move($item, 'silinme', '2', ['place' => 'stock', 'reason' => 'İtib'])->assertSessionHasErrors(['sure' => 'Silinməni təsdiq edin.']);
        $this->move($item, 'silinme', '2', ['place' => 'site', 'reason' => 'İtib', 'sure' => 1])->assertSessionHasErrors(['quantity' => 'Sahədə cəmi 0 m² var. Bundan çox yazmaq olmaz.']);
        $this->move($item, 'silinme', '2', ['place' => 'yox', 'reason' => 'İtib', 'sure' => 1])->assertSessionHasErrors('place');
        $this->assertSame(1, StockMovement::count());
    }

    public function test_typed_movement_is_checked(): void
    {
        $item = $this->line('14', '500');
        $this->bring($item, '10');
        foreach (['', '0', '-1', '1,00001', 'beş'] as $wrong) {
            $this->move($item, 'ver', $wrong)->assertSessionHasErrors('quantity');
        }
        $this->move($item, 'ver', '1', ['happened_on' => today()->addDay()->format('Y-m-d')])->assertSessionHasErrors('happened_on');
        $this->move($item, 'ver', '1', ['given_by' => '', 'taken_by' => ''])->assertSessionHasErrors(['given_by', 'taken_by']);
        $this->move($item, 'ver', '1', ['owner' => 'heç kim'])->assertSessionHasErrors('owner');
        $this->move($item, 'oğurla', '1')->assertNotFound();
        $this->assertSame(1, StockMovement::count());
    }

    public function test_return_to_the_supplier_is_tied_to_its_receipt(): void
    {
        $item = $this->line('14', '500');
        [$cheap, $dear] = [$this->bring($item, '30', '10'), $this->bring($item, '20', '16')];
        $return = fn ($receipt, string $quantity) => $this->move($item, 'techizatciya', $quantity, ['receipt_line_id' => $receipt->lines->sole()->id, 'reason' => 'Zay']);
        $return($dear, '21')->assertSessionHasErrors(['quantity' => 'Bu qəbuldan ən çox 20 m² qaytarmaq olar.']);
        $return($dear, '20')->assertSessionHasNoErrors();
        $return($dear, '1')->assertSessionHasErrors('quantity');
        // What went back takes its own price with it.
        $this->assertNumbers(['30', '10', '300'], [$this->stock($item)->onHand(), $this->stock($item)->averagePrice(), $this->stock($item)->value()]);
        $this->assertSame('16.0000', StockMovement::where('kind', 'supplier_return')->sole()->unit_price);
        $sources = $this->get(route('stock.move', [$this->project->id, $item->ref(), 'techizatciya']))->assertOk()->viewData('sources');
        $this->assertSame([$cheap->lines->sole()->id], $sources->pluck('id')->all());
        // Another material's receipt does not fit.
        $foreign = $this->bring($this->line('15', '500'), '5', '1');
        $return($foreign, '1')->assertSessionHasErrors('quantity');
    }

    public function test_mistake_is_corrected_by_the_opposite_movement(): void
    {
        $item = $this->line('14', '500');
        $this->bring($item, '100');
        $this->move($item, 'ver', '60');
        $issue = StockMovement::where('kind', 'issue')->sole();
        $url = route('stock.reverse', $issue->id);
        $this->post($url, ['reason' => ''])->assertSessionHasErrorsIn("back{$issue->id}", ['reason' => 'Səbəbi yazın.']);
        $this->post($url, ['reason' => 'Səhv miqdar'])->assertSessionHasNoErrors();
        $back = StockMovement::whereNotNull('reverses_id')->sole();
        $this->assertSame(['issue', 'site', 'stock', '60.0000', $issue->id, 'Səhv miqdar'], [$back->kind, $back->from_place, $back->to_place, $back->quantity, $back->reverses_id, $back->reason]);
        $this->assertNumbers(['100', '0'], [$this->stock($item)->at('stock'), $this->stock($item)->at('site')]);
        $this->get(route('stock.item', [$this->project->id, $item->ref()]))->assertSee('Geri alınıb')->assertSee('Geri alındı:');
        // Only once, and a correction itself is not corrected.
        $this->post($url, ['reason' => 'x'])->assertSessionHasErrorsIn("back{$issue->id}", ['reason']);
        $this->post(route('stock.reverse', $back->id), ['reason' => 'x'])->assertSessionHasErrorsIn("back{$back->id}", ['reason']);
        $this->assertSame(3, StockMovement::count());
    }

    public function test_used_material_is_not_turned_back(): void
    {
        $item = $this->line('14', '500');
        $this->bring($item, '100');
        $this->move($item, 'ver', '60');
        $this->useOnSite($item, '50');
        [$receipt, $issue, $use] = StockMovement::orderBy('id')->get()->all();
        foreach ([[$issue, 'B01-014: sahədə cəmi 10 m² qalıb. Əvvəlcə sonrakı əməliyyatları geri alın.'], [$receipt, 'B01-014: anbarda cəmi 40 m² qalıb. Əvvəlcə sonrakı əməliyyatları geri alın.'], [$use, 'Bu əməliyyat artıq geri alınıb və ya geri alına bilməz.']] as [$movement, $text]) {
            $this->post(route('stock.reverse', $movement->id), ['reason' => 'x'])->assertSessionHasErrorsIn("back{$movement->id}", ['reason' => $text]);
        }
        $this->assertSame(3, StockMovement::count());
    }

    public function test_turned_back_receipt_reopens_its_order(): void
    {
        $item = $this->line('14', '100');
        $order = $this->ordered($item, '100', '7');
        $receipt = $this->receive($order, '100');
        $this->post(route('stock.reverse', $receipt->lines->sole()->movement->id), ['reason' => 'Səhv'])->assertSessionHasNoErrors();
        $this->assertSame('ordered', $order->fresh()->status);
        $this->assertNumbers(['0', 'unknown'], [$this->stock($item)->onHand(), $this->stock($item)->averagePrice()]);
    }

    public function test_posted_movement_cannot_be_changed_or_deleted(): void
    {
        $this->bring($this->line('14', '500'), '100');
        $movement = StockMovement::sole();
        foreach ([fn () => $movement->update(['quantity' => '1']), fn () => $movement->delete()] as $attempt) {
            try {
                $attempt();
                $this->fail('The movement was changed.');
            } catch (LogicException) {
                $this->assertSame('100.0000', StockMovement::sole()->quantity);
            }
        }
        $this->expectException(LogicException::class);
        $this->useOnSite($this->line('15', '1'), '0');
    }

    public function test_second_press_moves_nothing_twice(): void
    {
        $item = $this->line('14', '500');
        $this->bring($item, '100');
        $key = $this->key();
        $this->move($item, 'ver', '60', ['form_key' => $key])->assertSessionHas('success');
        $this->move($item, 'ver', '60', ['form_key' => $key])->assertSessionHasNoErrors()->assertSessionHas('warning', 'Bu əməliyyat artıq saxlanılıb, təkrar yazılmadı.');
        $this->assertSame(2, StockMovement::count());
        $this->assertNumbers(['40'], [$this->stock($item)->at('stock')]);
    }

    public function test_empty_store_says_what_to_do_first(): void
    {
        $url = route('stock', $this->project->id);
        $this->switchTo('storekeeper')->get($url)->assertSee('Material gələndə “Material qəbul et” düyməsini basın.')->assertSee('Material qəbul et');
        $this->switchTo('foreman')->get($url)->assertSee('Anbar boşdur.')->assertDontSee('Material qəbul et”');
        $item = $this->line('14', '500');
        $this->get(route('stock.item', [$this->project->id, $item->ref()]))->assertOk()->assertSee('Bu material hələ anbara gəlməyib.');
        $this->get(route('stock.item', [$this->project->id, '00'.$item->ref()]))->assertOk();
        $this->get(route('stock.item', [$this->project->id, 'e999999999']))->assertNotFound();
    }

    public function test_large_project_stays_fast(): void
    {
        $lines = [];
        $first = $this->line('1', '100');
        foreach (range(2, 5000) as $number) {
            $lines[] = ['estimate_id' => $first->estimate_id, 'site_id' => $first->site_id, 'position' => $number, 'seq' => (string) $number, 'section' => 'Beton işləri', 'name' => "Material {$number}", 'kind' => 'material', 'unit' => 'kq', 'quantity' => '100', 'sale_price' => '1'];
        }
        foreach (array_chunk($lines, 500) as $chunk) {
            DB::table('estimate_lines')->insert($chunk);
        }
        $ids = DB::table('estimate_lines')->where('estimate_id', $first->estimate_id)->orderBy('id')->pluck('id');
        $movements = [];
        foreach ($ids->take(2000) as $id) {
            foreach ([['receipt', null, 'stock', '10'], ['issue', 'stock', 'site', '4'], ['use', 'site', null, '1']] as [$kind, $from, $to, $quantity]) {
                $movements[] = ['project_id' => $this->project->id, 'site_id' => $first->site_id, 'estimate_line_id' => $id, 'owner' => 'company', 'kind' => $kind, 'from_place' => $from, 'to_place' => $to, 'quantity' => $quantity, 'user_id' => $this->people['storekeeper']->id, 'happened_on' => today()->format('Y-m-d'), 'created_at' => now()];
            }
        }
        foreach (array_chunk($movements, 500) as $chunk) {
            DB::table('stock_movements')->insert($chunk);
        }
        $this->switchTo('storekeeper');
        foreach (['stock' => 25, 'requests.create' => 15] as $page => $most) {
            $this->switchTo($page === 'stock' ? 'storekeeper' : 'foreman');
            DB::flushQueryLog();
            DB::enableQueryLog();
            $started = microtime(true);
            $this->get(route($page, $this->project->id))->assertOk();
            $this->assertLessThan(3, microtime(true) - $started, "{$page} is slow");
            $this->assertLessThanOrEqual($most, count(DB::getQueryLog()), "{$page} makes too many queries");
        }
    }
}
