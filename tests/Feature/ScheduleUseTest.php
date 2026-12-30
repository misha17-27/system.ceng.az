<?php

namespace Tests\Feature;

use App\Models\EstimateLine;
use App\Models\Receipt;
use App\Models\ScheduleTask;
use App\Models\StockMovement;
use App\Support\Schedule\Schedule;
use App\Support\Schedule\WorkMaterial;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\ChecksSchedule;
use Tests\TestCase;

/** Concrete is used up the moment it comes, and the report that counts the work is approved a day later. In between nobody may be told to buy the same concrete once more. */
class ScheduleUseTest extends TestCase
{
    use ChecksSchedule, RefreshDatabase;

    private function site(string $code): int
    {
        return $this->project->sites()->where('code', $code)->sole()->id;
    }

    /** General concrete, and a work in each of the two buildings that needs some of it. @return array{EstimateLine, ScheduleTask, ScheduleTask, EstimateLine, EstimateLine} */
    private function twoBuildings(): array
    {
        $concrete = $this->line('1', '500', 'UM', ['kind' => 'material', 'name' => 'Beton', 'unit' => 'm³']);
        foreach (['B01' => ['2027-02-23', '2027-02-27', '100'], 'B02' => ['2027-03-01', '2027-03-06', '50']] as $site => [$from, $to, $quantity]) {
            $works[] = $this->work('2', $quantity, $site, ['name' => "Bünövrə {$site}", 'unit' => 'm³']);
            $tasks[] = $this->inForce(end($works), $quantity, $from, $to);
            $this->putMaterial(end($tasks), $concrete, ['quantity' => $quantity, 'delivery_days' => '1'])->assertSessionHasNoErrors();
        }

        return [$concrete, ...$tasks, ...$works];
    }

    /** @param array<string, string> $uses by building. None: all of it in the building of its own position */
    private function poured(Receipt $receipt, string $quantity, array $uses = []): Receipt
    {
        $line = $receipt->lines()->sole();
        if ($uses) {
            $this->post(route('receipts.save', $receipt->id), ['action' => "uses-{$line->id}", 'lines' => [$line->id => ['quantity' => $quantity]]]);
            $rows = collect($uses)->mapWithKeys(fn (string $quantity, string $code) => [$this->site($code) => $quantity])->all();
            $this->post(route('receipts.uses', [$receipt->id, $line->id]), ['rows' => $rows])->assertSessionHasNoErrors();
        }
        $form = ['quantity' => $quantity, 'uses' => $line->refresh()->usesMark(), ...$uses ? [] : ['used_up' => '1']];
        $this->post(route('receipts.save', $receipt->id), ['action' => 'post', 'lines' => [$line->id => $form]])->assertSessionHas('success');

        return $receipt->refresh();
    }

    /** What the work needs, what of it is there, on its way and still to be bought. @param ?list<string> $expected null when it needs nothing any more */
    private function assertNeed(?array $expected, ScheduleTask $task): void
    {
        $need = (new Schedule($this->project->fresh()))->materials()->first(fn (WorkMaterial $need) => $need->work->task->id === $task->id);
        $this->assertSame($expected === null, $need === null);
        $need && $this->assertNumbers($expected, [$need->needed, $need->here, $need->coming->plus($need->delayed), $need->missing]);
    }

    public function test_what_was_poured_is_not_bought_once_more_until_the_report_is_approved(): void
    {
        $concrete = $this->line('1', '100', 'B01', ['name' => 'Beton', 'unit' => 'm³']);
        $task = $this->inForce($concrete, '100', '2027-02-23', '2027-03-06');
        $order = $this->ordered($concrete, '100', '80');
        $order->update(['expected_on' => '2027-02-22']);
        $this->assertNeed(['100', '0', '100', '0'], $task);

        $this->travelTo('2027-02-23 09:00');
        $this->poured($this->startReceipt($order), '90');
        $this->assertNumbers(['0', '90'], [$this->stock($concrete)->onHand(), $this->stock($concrete)->used()]);
        $after = ['10', '0', '10', '0'];
        $this->assertNeed($after, $task);
        // Only the last 10 m³ are waited for.
        $late = 'Sifariş № 1, Metal MMC: 22.02.2027 tarixində gəlməli idi. “Beton” işi üçün Beton 10 m³ 23.02.2027 tarixinə qədər lazımdır';
        $begins = 'work_start: Beton (B01-001): bu gün başlamalıdır. Hazır deyil: Beton 10 m³ sahədə yoxdur';
        $this->assertSame(["delivery: {$late}"], $this->told('buyer'));
        $this->assertSame(["delivery: {$late}", $begins], $this->told('manager'));
        $this->assertSame(['work_material: Beton (B01-001): 10 m³ gecikir, 23.02.2027 tarixinə qədər sahədə olmalıdır. İş: Beton, 23.02.2027', $begins], $this->told('foreman'));
        $this->assertStringNotContainsString('90 m³', $this->schedule('materiallar'));

        // The report changes only who says it: before it the receipt, after it the work itself.
        $report = $this->reported([[$concrete, '90']]);
        $this->assertNeed($after, $task);
        $this->approve($report)->assertSessionHasNoErrors();
        $this->assertNeed($after, $task);
    }

    public function test_every_building_has_had_its_own_part(): void
    {
        [$concrete, $first, $second, $foundation] = $this->twoBuildings();
        $this->assertNeed(['100', '0', '0', '100'], $first);
        $this->assertNeed(['50', '0', '0', '50'], $second);
        $this->poured($this->startReceipt($this->ordered($concrete, '100', '80', ['for_site_id' => 'none'])), '90', ['B01' => '60', 'B02' => '30']);
        $this->assertNeed(['40', '0', '10', '30'], $first);
        $this->assertNeed(['20', '0', '0', '20'], $second);

        // What the report of one building says does not speak for the other one.
        $this->approve($this->reported([[$foundation, '60']]))->assertSessionHasNoErrors();
        $this->assertNeed(['40', '0', '10', '30'], $first);
        $this->assertNeed(['20', '0', '0', '20'], $second);
        // And if the report says that nothing was done, then nothing was, as with material that a report takes from the site.
        $report = $this->report(site: 'B02', more: ['idle_reason' => 'Yağış']);
        $this->post(route('reports.send', $report->id))->assertSessionHasNoErrors();
        $this->approve($report->refresh())->assertSessionHasNoErrors();
        $this->assertNeed(['50', '0', '0', '50'], $second);
    }

    /** It came in the evening, and the foreman has written the work into the report of the next day. */
    public function test_the_report_of_the_next_day_may_count_it(): void
    {
        $concrete = $this->line('1', '100', 'B01', ['name' => 'Beton', 'unit' => 'm³']);
        $task = $this->inForce($concrete, '100', '2027-02-23', '2027-03-06');
        $this->travelTo('2027-02-23 18:00');
        $this->poured($this->startReceipt($this->ordered($concrete, '60')), '60');
        $this->assertNeed(['40', '0', '0', '40'], $task);
        // On the next day 20 more were poured, and the report of that day counts all of it.
        $this->travelTo('2027-02-24 18:00');
        $this->poured($this->startReceipt($this->ordered($concrete, '20')), '20');
        $this->assertNeed(['20', '0', '0', '20'], $task);
        $report = $this->reported([[$concrete, '80']]);
        $this->assertNeed(['20', '0', '0', '20'], $task);
        $this->approve($report)->assertSessionHasNoErrors();
        $this->assertNeed(['20', '0', '0', '20'], $task);
        $this->assertCount(1, array_filter($this->told('buyer'), fn (string $text) => str_starts_with($text, 'purchase')));
    }

    /** The report of the second day is about its own concrete first. That of the first day still waits. */
    public function test_a_later_report_counts_its_own_day_first(): void
    {
        $concrete = $this->line('1', '100', 'B01', ['name' => 'Beton', 'unit' => 'm³']);
        $task = $this->inForce($concrete, '100', '2027-02-23', '2027-03-06');
        $this->travelTo('2027-02-23 18:00');
        $this->poured($this->startReceipt($this->ordered($concrete, '50')), '50');
        $first = $this->reported([[$concrete, '50']]);
        $this->travelTo('2027-02-24 18:00');
        $this->poured($this->startReceipt($this->ordered($concrete, '30')), '30');
        $this->approve($this->reported([[$concrete, '30']]))->assertSessionHasNoErrors();
        $this->assertNeed(['20', '0', '0', '20'], $task);
        $this->approve($first)->assertSessionHasNoErrors();
        $this->assertNeed(['20', '0', '0', '20'], $task);
    }

    /** Poured into the general area, and the foreman of a building reports it. A little more came than the work needed by the plan. */
    public function test_a_building_may_count_what_went_into_the_general_area(): void
    {
        $concrete = $this->line('1', '100', 'UM', ['name' => 'Beton', 'unit' => 'm³']);
        [$this->line('3', '10', 'B01'), $this->line('4', '10', 'B02')];
        $task = $this->inForce($concrete, '100', '2027-02-23', '2027-03-06');
        $this->travelTo('2027-02-23 18:00');
        $this->poured($this->startReceipt($this->ordered($concrete, '60', more: ['for_site_id' => 'none'])), '60', ['UM' => '60']);
        $this->assertNeed(['40', '0', '0', '40'], $task);
        $this->approve($this->reported([[$concrete, '57']]))->assertSessionHasNoErrors();
        $this->assertNeed(['43', '0', '0', '43'], $task);
    }

    /** Two foremen write about the same building and day. The report that comes first is about something else, and the concrete stands in the other one. */
    public function test_the_report_of_another_foreman_changes_nothing(): void
    {
        [$concrete, $other] = [$this->line('1', '100', 'B01', ['name' => 'Beton', 'unit' => 'm³']), $this->line('2', '50')];
        $task = $this->inForce($concrete, '100', '2027-02-23', '2027-03-06');
        $this->travelTo('2027-02-23 18:00');
        $this->poured($this->startReceipt($this->ordered($concrete, '60')), '60');
        $mine = $this->reported([[$concrete, '40']]);
        $this->approve($this->reported([[$other, '10'], [$concrete, '20']], who: 'manager'), 'director')->assertSessionHasNoErrors();
        // Of the 60 one report has counted 20, and the other 40 are still to be counted.
        $this->assertNeed(['40', '0', '0', '40'], $task);
        $this->approve($mine)->assertSessionHasNoErrors();
        $this->assertNeed(['40', '0', '0', '40'], $task);
    }

    /** The report has finished one work, and another one needs the same concrete. What went into the first one was not poured for the second one. */
    public function test_a_finished_work_has_had_its_own_part(): void
    {
        $concrete = $this->line('1', '500', 'B01', ['kind' => 'material', 'name' => 'Beton', 'unit' => 'm³']);
        foreach (['2' => ['2027-02-23', '2027-02-27', '30'], '3' => ['2027-03-01', '2027-03-06', '40']] as $seq => [$from, $to, $quantity]) {
            $tasks[] = $task = $this->inForce($this->work((string) $seq, '100', more: ['name' => "Divar {$seq}", 'unit' => 'm²']), '100', $from, $to);
            $this->putMaterial($task, $concrete, ['quantity' => $quantity])->assertSessionHasNoErrors();
        }
        [$first, $second] = $tasks;
        $this->travelTo('2027-02-23 18:00');
        $this->poured($this->startReceipt($this->ordered($concrete, '30')), '30');
        $this->travelTo('2027-02-24 18:00');
        $this->approve($this->reported([[$first->line()->sole(), '100']]))->assertSessionHasNoErrors();
        $this->assertNeed(null, $first);
        $this->assertNeed(['40', '0', '0', '40'], $second);
    }

    /** A work of the general area is done in all the buildings, and the report of each of them may count it. */
    public function test_what_a_building_did_not_need_itself_went_into_the_general_work(): void
    {
        $concrete = $this->line('1', '500', 'UM', ['name' => 'Beton', 'unit' => 'm³']);
        $general = $this->inForce($concrete, '500', '2027-03-01', '2027-03-20');
        $own = $this->inForce($this->work('2', '40', 'B01', ['name' => 'Bünövrə', 'unit' => 'm³']), '40', '2027-03-08', '2027-03-13');
        $this->putMaterial($own, $concrete, ['quantity' => '40'])->assertSessionHasNoErrors();
        $this->line('3', '10', 'B02');
        $this->poured($this->startReceipt($this->ordered($concrete, '100', '80', ['for_site_id' => 'none'])), '90', ['B01' => '60', 'B02' => '30']);
        // The foundation of the first building has had its 40, though it begins later. The other 20 and all of the second building went into the general work.
        $this->assertNeed(null, $own);
        $this->assertNeed(['450', '0', '10', '440'], $general);

        // The report of the first building says the same, and about the second one there is none yet.
        $this->approve($this->reported([[$own->line, '40'], [$concrete, '20']]))->assertSessionHasNoErrors();
        $this->assertNeed(['450', '0', '10', '440'], $general);
    }

    public function test_the_work_that_begins_first_has_had_it_first(): void
    {
        $concrete = $this->line('1', '500', 'B01', ['kind' => 'material', 'name' => 'Beton', 'unit' => 'm³']);
        $tasks = [];
        foreach (['2' => ['2027-03-01', '2027-03-06', '40'], '3' => ['2027-02-23', '2027-02-27', '30']] as $seq => [$from, $to, $quantity]) {
            $tasks[] = $task = $this->inForce($this->work((string) $seq, $quantity, more: ['name' => "Divar {$seq}", 'unit' => 'm³']), $quantity, $from, $to);
            $this->putMaterial($task, $concrete, ['quantity' => $quantity])->assertSessionHasNoErrors();
        }
        $receipt = $this->poured($this->startReceipt($this->ordered($concrete, '50')), '50');
        [$later, $sooner] = $tasks;
        $this->assertNeed(null, $sooner);
        $this->assertNeed(['20', '0', '0', '20'], $later);

        // What was used up is turned back together with the receipt, and all of it has to come once more.
        $this->switchTo('storekeeper')->post(route('receipts.cancel', $receipt->id), ['reason' => 'Səhv qaimə'])->assertSessionHasNoErrors();
        $this->assertNeed(['30', '0', '30', '0'], $sooner);
        $this->assertNeed(['40', '0', '20', '20'], $later);
    }

    /** A return to the supplier that was turned back is a reverse movement of the same line. The receipt itself still stands. */
    public function test_a_return_that_was_turned_back_changes_nothing(): void
    {
        [$concrete, $first] = $this->twoBuildings();
        $receipt = $this->poured($this->startReceipt($this->ordered($concrete, '90', more: ['for_site_id' => 'none'])), '90', ['B01' => '60']);
        $this->move($concrete, 'techizatciya', '10', ['receipt_line_id' => $receipt->lines()->sole()->id, 'reason' => 'Zay'])->assertSessionHasNoErrors();
        $this->post(route('stock.reverse', StockMovement::where('kind', 'supplier_return')->sole()->id), ['reason' => 'Səhv'])->assertSessionHasNoErrors();
        $this->assertNeed(['40', '30', '0', '10'], $first);
    }
}
