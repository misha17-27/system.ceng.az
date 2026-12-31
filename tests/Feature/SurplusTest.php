<?php

namespace Tests\Feature;

use App\Models\EstimateLine;
use App\Models\MaterialRequestLine;
use App\Models\Notice;
use App\Models\PurchaseOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\ChecksDrawings;
use Tests\OrdersFromDrawings;
use Tests\TestCase;

/** Material that is on its way although nobody needs it any more, and the reasons for buying more than is needed. */
class SurplusTest extends TestCase
{
    use ChecksDrawings, OrdersFromDrawings, RefreshDatabase;

    /**
     * Sorted by the number of the order: as words "order:100" would stand before "order:98".
     *
     * @return array<string, string> what one person has not read about orders that are too much, by order
     */
    private function surplus(string $who = 'buyer'): array
    {
        return Notice::where('type', 'surplus')->where('notifiable_id', $this->people[$who]->id)->whereNull('read_at')->get()->sortBy('subject', SORT_NATURAL)->mapWithKeys(fn (Notice $notice) => [$notice->subject => str_replace("\u{00A0}", ' ', $notice->data['text'])])->all();
    }

    private function orderPage(PurchaseOrder $order, string $who = 'buyer'): string
    {
        return $this->said($this->switchTo($who)->get(route('orders.show', $order->id))->assertOk());
    }

    /** In a small firm the director does everything himself, the new version too. */
    public function test_whoever_loads_the_smaller_estimate_alone_learns_what_is_ordered_too_much(): void
    {
        $order = $this->ordered($this->plaster, '480');
        $this->project->members()->detach([$this->people['buyer']->id, $this->people['manager']->id]);
        $estimate = $this->project->estimates()->first();
        $this->switchTo('director')->post(route('estimates.renew', $estimate->id), ['file' => $this->workbook([$this->row('1', 'Fasad suvağı', '400')], $estimate->number)])->assertSessionHasNoErrors();
        $url = route('estimates.compare', $estimate->id);
        $this->post($url, ['action' => 'save', 'version' => $this->versionOf($url)])->assertSessionHasNoErrors()->assertRedirect(route('estimates.show', $estimate->id));
        $this->assertSame('400.0000', $this->plaster->refresh()->quantity);
        $this->assertStringContainsString('80 m² artıqdır', $this->orderPage($order, 'director'));
    }

    /** One order has two materials. The estimate needs less of the first one, everybody has read that, and then less of the second one. */
    public function test_what_was_too_much_before_the_next_version_still_is(): void
    {
        $brick = $this->line('2', '1000', more: ['name' => 'Kərpic']);
        $order = $this->buy([[$this->decided($this->plaster, '480'), '480', '10'], [$this->decided($brick, '1000'), '1000', '1']]);
        $this->renewEstimate([$this->row('1', 'Fasad suvağı', '400'), $this->row('2', 'Kərpic', '1000')]);
        foreach (['buyer', 'manager'] as $who) {
            $this->assertStringContainsString('Fasad suvağı (B01-001): 80 m² artıqdır', $this->orderPage($order, $who));
        }
        $this->assertSame([], $this->surplus());
        $this->renewEstimate([$this->row('1', 'Fasad suvağı', '400'), $this->row('2', 'Kərpic', '700')]);
        $page = $this->orderPage($order);
        $this->assertStringContainsString('Kərpic (B01-002): 300 m² artıqdır', $page);
        $this->assertStringContainsString('Fasad suvağı (B01-001): 80 m² artıqdır', $page);
    }

    /** It was ordered because of the drawing, then the estimate got it, and now the estimate has less of it. */
    public function test_what_was_ordered_under_another_code_is_too_much_as_well(): void
    {
        $film = $this->volume($this->drawing(), 'Hidroizolyasiya', '150');
        $this->decideGap($this->gap($film), 'extra')->assertSessionHasNoErrors();
        $this->orderFrom($this->gap($film))->assertSessionHasNoErrors();
        $this->buyAll();
        $order = PurchaseOrder::sole();
        $this->renewEstimate([$this->row('1', 'Fasad suvağı', '480'), $this->row('2', 'Hidroizolyasiya', '150')]);
        $line = EstimateLine::where('name', 'Hidroizolyasiya')->sole();
        $this->assertNumbers(['0'], [$this->need($line)->toBuy()]);
        $this->assertSame([], $this->surplus());
        $this->renewEstimate([$this->row('1', 'Fasad suvağı', '480'), $this->row('2', 'Hidroizolyasiya', '100')]);
        $this->assertNumbers(['-50'], [$this->need($line->refresh())->toBuy()]);
        // The drawing still has 150, so that has to be looked at first.
        $this->assertSame(["order:{$order->id}" => 'Sifariş № 1, Metal MMC. Hidroizolyasiya (B01-002): 50 m² artıq ola bilər, cizgi ilə fərq yenidən yoxlanmalıdır'], $this->surplus());
        $this->correctVolume($film, ['quantity' => '100'])->assertSessionHasNoErrors();
        $this->assertSame(["order:{$order->id}" => 'Sifariş № 1, Metal MMC. Hidroizolyasiya (B01-002): 50 m² artıqdır, indi cəmi 100 m² lazımdır'], $this->surplus());
        $this->assertStringContainsString('50 m² artıqdır', $this->orderPage($order));
    }

    /** 480 of the estimate and 40 more of the drawing are ordered. The next version of the estimate has 470, so somebody has to look at the drawing again, and it may well be needed after all. */
    public function test_what_the_drawings_asked_for_is_too_much_only_when_somebody_has_decided_so(): void
    {
        $this->volume($this->drawing(), $this->plaster, '520');
        $this->decideGap($this->gap($this->plaster), 'extra')->assertSessionHasNoErrors();
        $order = $this->ordered($this->plaster, '520');
        $this->renewEstimate([$this->row('1', 'Fasad suvağı', '470')]);
        $this->assertTrue($this->gap($this->plaster)->isOpen());
        $perhaps = 'Fasad suvağı (B01-001): 50 m² artıq ola bilər, cizgi ilə fərq yenidən yoxlanmalıdır';
        $this->assertSame(["order:{$order->id}" => "Sifariş № 1, Metal MMC. {$perhaps}"], $this->surplus());
        $this->assertStringContainsString("{$perhaps}. Qərar verilənə qədər sifarişi ləğv etməyin.", $this->orderPage($order));
        // It is needed, and then there is nothing to say.
        $this->decideGap($this->gap($this->plaster), 'extra')->assertSessionHasNoErrors();
        $this->assertSame([], $this->surplus('manager'));
        $this->assertStringNotContainsString('m² artıq', $this->orderPage($order));
        // Somebody thinks again: the customer brings it. Whoever has read that it may be so does not know that it is.
        $this->decideGap($this->gap($this->plaster), 'customer')->assertSessionHasNoErrors();
        $sure = 'Fasad suvağı (B01-001): 50 m² artıqdır, indi cəmi 470 m² lazımdır';
        foreach (['buyer', 'manager'] as $who) {
            $this->assertSame(["order:{$order->id}" => "Sifariş № 1, Metal MMC. {$sure}"], $this->surplus($who));
        }
        $this->assertStringContainsString("{$sure}. Bu sifarişi ləğv edib lazım olan qədər yenidən sifariş vermək olar.", $this->orderPage($order));
    }

    /** It was asked for because of the drawing. Then its new sheet does not say how much it is, or the estimate has two lines of that name and nobody knows which of them it is. */
    public function test_what_was_asked_for_is_not_called_unneeded_while_nobody_can_say_how_much_it_is(): void
    {
        $drawing = $this->drawing();
        $volumes = [$this->volume($drawing, 'Şurup', '5000', ['unit' => 'ədəd']), $this->volume($drawing, 'Hidroizolyasiya', '150')];
        foreach ($volumes as $volume) {
            $this->decideGap($this->gap($volume), 'included')->assertSessionHasNoErrors();
            $this->orderFrom($this->gap($volume))->assertSessionHasNoErrors();
            $this->send()->assertSessionHasNoErrors();
        }
        [$screws, $film] = MaterialRequestLine::orderBy('id')->get()->each(fn (MaterialRequestLine $line) => $this->decide($line, '0')->assertSessionHasNoErrors())->all();
        $this->correctVolume($volumes[0], ['quantity' => null])->assertSessionHasNoErrors();
        $this->renewEstimate([$this->row('1', 'Fasad suvağı', '480'), $this->row('2', 'Hidroizolyasiya', '100', ['spec' => 'Bitum']), $this->row('3', 'Hidroizolyasiya', '50', ['spec' => 'PVC'])]);
        $this->assertStringNotContainsString('lazım deyil', $this->said($this->switchTo('buyer')->get(route('orders.create', $this->project->id))->assertOk()));
        $this->post(route('orders.store', $this->project->id), $this->orderForm([[$screws, '5000', '0.05'], [$film, '150', '4']]))->assertSessionHasNoErrors();
        $this->assertSame(2, PurchaseOrder::sole()->lines()->count());
    }

    /** The supplier gets another name while one of two orders has not been read about yet. */
    public function test_whoever_has_read_it_is_not_told_once_more_because_of_a_name(): void
    {
        [$first, $second] = [$this->ordered($this->plaster, '300'), $this->ordered($this->plaster, '180')];
        $this->renewEstimate([$this->row('1', 'Fasad suvağı', '200')]);
        $this->assertSame(["order:{$first->id}", "order:{$second->id}"], array_keys($this->surplus()));
        $this->orderPage($first);
        $edit = route('suppliers.edit', $this->supplier->id);
        $this->switchTo('buyer')->put(route('suppliers.update', $this->supplier->id), ['name' => 'Polad', 'version' => $this->versionOf($edit)])->assertSessionHasNoErrors();
        $this->assertSame(["order:{$second->id}" => 'Sifariş № 2, Polad. Fasad suvağı (B01-001): 180 m² artıqdır, indi cəmi 200 m² lazımdır'], $this->surplus());
    }

    public function test_a_receipt_posted_by_mistake_does_not_silence_the_notice(): void
    {
        $order = $this->ordered($this->plaster, '480');
        $this->renewEstimate([$this->row('1', 'Fasad suvağı', '400')]);
        $this->orderPage($order, 'manager');
        $before = $this->surplus();
        $this->assertCount(1, $before);
        $receipt = $this->receive($order, '480');
        $this->assertSame([], $this->surplus());
        $this->switchTo('storekeeper')->post(route('receipts.cancel', $receipt->id), ['reason' => 'Səhv yazılıb'])->assertSessionHasNoErrors();
        // It is on its way again. The manager has read that already.
        $this->assertSame([$before, []], [$this->surplus(), $this->surplus('manager')]);
    }

    /** Everybody has read about the last order, and it comes all the same. What the first one brings too much can still be called off. */
    public function test_the_order_before_the_last_one_is_told_of_whoever_has_read_about_the_last_one(): void
    {
        [$first, $second] = [$this->ordered($this->plaster, '300'), $this->ordered($this->plaster, '180')];
        $this->renewEstimate([$this->row('1', 'Fasad suvağı', '400')]);
        $this->orderPage($second);
        $this->orderPage($second, 'manager');
        $this->receive($second, '180');
        foreach (['buyer', 'manager'] as $who) {
            $this->assertSame(["order:{$first->id}"], array_keys($this->surplus($who)));
            $this->assertStringContainsString('80 m² artıqdır', $this->orderPage($first, $who));
        }
        // Read once, it is not told again because of something else.
        $this->receive($first, '100');
        $this->assertSame([[], []], [$this->surplus(), $this->surplus('manager')]);
    }

    /** The last order is too much, nobody calls it off, and it comes. Now it is the first one that brings what nobody needs. */
    public function test_when_the_last_order_has_come_the_one_before_it_is_too_much(): void
    {
        [$first, $second] = [$this->ordered($this->plaster, '300'), $this->ordered($this->plaster, '180')];
        $this->renewEstimate([$this->row('1', 'Fasad suvağı', '400')]);
        $this->assertSame(["order:{$second->id}" => 'Sifariş № 2, Metal MMC. Fasad suvağı (B01-001): 80 m² artıqdır, indi cəmi 400 m² lazımdır'], $this->surplus());
        $this->receive($second, '180');
        $this->assertNumbers(['-80'], [$this->need($this->plaster->refresh())->toBuy()]);
        $this->assertSame(["order:{$first->id}" => 'Sifariş № 1, Metal MMC. Fasad suvağı (B01-001): 80 m² artıqdır, indi cəmi 400 m² lazımdır'], $this->surplus());
    }

    /** One more order that is too much must not cost one more query. */
    /** One receipt is turned back as a whole, the other one by its only movement. */
    public function test_when_the_last_order_has_come_by_mistake_it_is_too_much_again(): void
    {
        $brick = $this->line('2', '480', more: ['name' => 'Kərpic']);
        $receipts = [];
        foreach ([$this->plaster, $brick] as $line) {
            $this->ordered($line, '300');
            $receipts[] = $this->receive($this->ordered($line, '180'), '180');
        }
        $this->renewEstimate([$this->row('1', 'Fasad suvağı', '400'), $this->row('2', 'Kərpic', '400')]);
        $this->assertSame(['Sifariş № 1, Metal MMC. Fasad suvağı (B01-001): 80 m² artıqdır, indi cəmi 400 m² lazımdır', 'Sifariş № 3, Metal MMC. Kərpic (B01-002): 80 m² artıqdır, indi cəmi 400 m² lazımdır'], array_values($this->surplus()));
        $this->switchTo('storekeeper')->post(route('receipts.cancel', $receipts[0]->id), ['reason' => 'Səhv yazılıb'])->assertSessionHasNoErrors();
        $this->post(route('stock.reverse', $receipts[1]->lines()->first()->movement->id), ['reason' => 'Səhv yazılıb'])->assertSessionHasNoErrors();
        $this->assertSame(['Sifariş № 2, Metal MMC. Fasad suvağı (B01-001): 80 m² artıqdır, indi cəmi 400 m² lazımdır', 'Sifariş № 4, Metal MMC. Kərpic (B01-002): 80 m² artıqdır, indi cəmi 400 m² lazımdır'], array_values($this->surplus()));
    }

    public function test_many_orders_that_are_too_much_are_told_with_as_many_queries_as_two(): void
    {
        $count = function (int $orders): int {
            $project = $this->project = $this->makeProject("Obyekt {$orders}");
            $project->members()->attach(array_column($this->people, 'id'));
            $rows = [];
            foreach (range(1, $orders) as $number) {
                $line = $this->line((string) $number, '100', more: ['name' => "Material {$number}"]);
                $this->ordered($line, '100');
                $rows[] = $this->row((string) $number, "Material {$number}", '90');
            }
            $estimate = $project->estimates()->first();
            $this->switchTo('estimator')->post(route('estimates.renew', $estimate->id), ['file' => $this->workbook($rows, $estimate->number)])->assertSessionHasNoErrors();
            $url = route('estimates.compare', $estimate->id);
            $version = $this->versionOf($url);
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->post($url, ['action' => 'save', 'version' => $version])->assertSessionHasNoErrors()->assertRedirect(route('estimates.show', $estimate->id));
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();
            $this->assertSame($orders, Notice::where('type', 'surplus')->where('project_id', $project->id)->distinct()->count('subject'));

            return $queries;
        };
        $two = $count(2);
        $this->assertLessThanOrEqual($two + 2, $count(12));
    }

    /** The foreman has asked for all of it, and then for 50 more and said why. Which of the two is bought first must not matter. */
    public function test_a_reason_that_stands_in_a_request_is_not_asked_for_again(): void
    {
        $first = $this->decided($this->plaster, '480');
        $more = $this->decided($this->plaster, '50', ['excess_reason' => 'Tullantı üçün']);
        $this->buy([[$more, '50', '12']]);
        $form = $this->said($this->switchTo('buyer')->get(route('orders.create', $this->project->id))->assertOk());
        $this->assertStringNotContainsString('amma indi cəmi 430 m² lazımdır', $form);
        $this->post(route('orders.store', $this->project->id), $this->orderForm([[$first, '480', '12']]))->assertSessionHasNoErrors();
        $this->assertSame(2, PurchaseOrder::count());
    }

    /** The reason belongs to what was asked for later. It does not let the older request have more than the estimate needs. */
    public function test_a_reason_of_another_request_does_not_cover_more_than_was_asked_for_with_it(): void
    {
        $first = $this->decided($this->plaster, '480');
        $more = $this->decided($this->plaster, '50', ['excess_reason' => 'Tullantı üçün']);
        $this->buy([[$more, '50', '12']]);
        $place = fn (string $quantity) => $this->switchTo('buyer')->post(route('orders.store', $this->project->id), $this->orderForm([[$first, $quantity, '12']]));
        $place('500')->assertSessionHasErrors("lines.{$first->id}.excess_reason");
        // A smaller estimate has come. How much of the 50 is too much now nobody has said, so the buyer is asked.
        $this->travel(1)->minutes();
        $this->renewEstimate([$this->row('1', 'Fasad suvağı', '400')]);
        $place('400')->assertSessionHasErrors("lines.{$first->id}.excess_reason");
        $place('350')->assertSessionHasNoErrors();
        $this->assertSame(2, PurchaseOrder::count());
    }

    /** The reminder of the delivery and that of the payment follow the new name of the supplier. What has been ordered too much is said about the same order. */
    public function test_what_is_too_much_names_the_supplier_as_it_is_called_now(): void
    {
        $order = $this->ordered($this->plaster, '480');
        $this->renewEstimate([$this->row('1', 'Fasad suvağı', '250')]);
        $said = fn (string $name) => ["order:{$order->id}" => "Sifariş № 1, {$name}. Fasad suvağı (B01-001): 230 m² artıqdır, indi cəmi 250 m² lazımdır"];
        $this->assertSame($said('Metal MMC'), $this->surplus());
        $edit = route('suppliers.edit', $this->supplier->id);
        $this->switchTo('buyer')->put(route('suppliers.update', $this->supplier->id), ['name' => 'Metal və oğulları', 'version' => $this->versionOf($edit)])->assertSessionHasNoErrors();
        $this->assertSame($said('Metal və oğulları'), $this->surplus());
        // Whoever has read it is not told once more because of a name.
        $this->orderPage($order);
        $this->put(route('suppliers.update', $this->supplier->id), ['name' => 'Metal', 'version' => $this->versionOf($edit)])->assertSessionHasNoErrors();
        $this->assertSame([], $this->surplus());
    }
}
