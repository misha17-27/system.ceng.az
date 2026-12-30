<?php

namespace Tests\Feature;

use App\Models\DailyReport;
use App\Models\EstimateLine;
use App\Models\MaterialRequestLine;
use App\Models\ScheduleTask;
use App\Support\Supply\Kept;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\ChecksChanges;
use Tests\MakesWorkbook;
use Tests\SharesMaterial;
use Tests\TestCase;

/** When the works of a building are over, what it had asked for them is there for the others. What it asks for after that is its own: nobody knows for what. */
class WorksOverTest extends TestCase
{
    use ChecksChanges, MakesWorkbook, RefreshDatabase, SharesMaterial;

    /** A new version of the estimate that does not have this line any more. */
    private function leaveOut(EstimateLine $gone): void
    {
        $kinds = ['material' => 'Material', 'work' => 'İş', 'both' => 'İş və material'];
        $rows = EstimateLine::with('site')->where('estimate_id', $gone->estimate_id)->whereKeyNot($gone->id)->orderBy('id')->get()->map(fn (EstimateLine $line) => $this->row($line->seq, $line->name, box($line->quantity), [
            'site' => $line->site->code, 'section' => $line->section, 'unit' => $line->unit, 'kind' => $kinds[$line->kind], ...$line->kind === 'work' ? ['purchase_price' => null] : [], ...$line->kind === 'material' ? ['labor_price' => null] : [],
        ]));
        $this->people['estimator']->forceFill(['can_view_costs' => true])->save();
        $this->renewEstimate($rows->all());
        $this->assertTrue($gone->refresh()->isRemoved());
    }

    /** The works of Bina 01 are over. After that it asks for 20 bags, and nobody knows for what: they are its own. Later somebody puts the finished work into other words and gives it to another person. */
    public function test_a_finished_work_that_is_changed_takes_nothing_from_a_later_request(): void
    {
        $done = $this->needing('B01', '10', '2027-03-01');
        $wall = $this->needing('B02', '20', '2027-03-15');
        $this->travel(1)->days();
        $this->day('B01', [[$done->line, '10']]);
        $this->travel(1)->days();
        $this->bring($this->cement, '20');
        $this->decide($this->ask($this->cement, '20', $this->forSite('B01')), '20')->assertSessionHasNoErrors();
        $this->assertSame(['20', '20', '0', '0'], $this->kept());
        $this->assertSame(['20', '0', '0', '20'], $this->given($wall));
        $this->travel(1)->days();
        $this->change($done->refresh(), ['title' => 'Bünövrə, birinci hissə', 'responsible_id' => $this->people['manager']->id])->assertSessionHasNoErrors();
        $this->assertSame(['20', '0', '0', '20'], $this->given($wall));
        $this->assertSame([], $this->unread('storekeeper', 'reserve'));
    }

    /** The same, and a report of the finished work is corrected: one more worker, the same cubic metres. */
    public function test_a_correction_of_an_old_report_takes_nothing_from_a_later_request(): void
    {
        $done = $this->needing('B01', '10', '2027-03-01');
        $wall = $this->needing('B02', '20', '2027-03-15');
        $this->travel(1)->days();
        $report = $this->day('B01', [[$done->line, '10']]);
        $this->travel(1)->days();
        $this->bring($this->cement, '20');
        $this->decide($this->ask($this->cement, '20', $this->forSite('B01')), '20')->assertSessionHasNoErrors();
        $this->assertSame(['20', '0', '0', '20'], $this->given($wall));
        $this->travel(1)->days();
        $this->correctReport($report, fn (DailyReport $new) => $this->put(route('reports.edit', $new->id), ['work_date' => $new->work_date->format('Y-m-d'), 'weather' => 'clear', 'workers' => '13'])->assertSessionHasNoErrors());
        $this->assertSame(['20', '0', '0', '20'], $this->given($wall));
        $this->assertSame([], $this->unread('storekeeper', 'reserve'));
    }

    /** He began to write the request while the works were still going on, and has sent it when they were over. */
    public function test_a_request_counts_from_the_moment_when_it_was_sent(): void
    {
        $done = $this->needing('B01', '10', '2027-03-01');
        $wall = $this->needing('B02', '20', '2027-03-15');
        $form = $this->requestForm($this->cement, '20', $this->forSite('B01'));
        $this->switchTo('foreman')->post(route('requests.create', $this->project->id), $form)->assertSessionHasNoErrors();
        $line = MaterialRequestLine::where('form_key', $form['form_key'])->sole();
        $this->travel(1)->days();
        $this->day('B01', [[$done->line, '10']]);
        $this->travel(1)->days();
        $this->switchTo('foreman')->post(route('requests.send', $line->request_id))->assertSessionHasNoErrors();
        $this->bring($this->cement, '20');
        $this->decide($line->refresh(), '20')->assertSessionHasNoErrors();
        $this->assertSame(['20', '0', '0', '20'], $this->given($wall));
    }

    /** In the evening Bina 01 has written that its last work is done. In the morning it asks for 20 bags for something else, and they are put aside for it. At noon the manager approves the report of yesterday. */
    public function test_a_report_that_is_approved_later_tells_of_its_own_day(): void
    {
        $done = $this->needing('B01', '10', '2027-03-01');
        $wall = $this->needing('B02', '20', '2027-03-15');
        $this->bring($this->cement, '20');
        $this->travel(1)->days();
        $this->fill($report = $this->report('foreman', 'B01'), [[$done->line, '10']]);
        $this->post(route('reports.send', $report->id))->assertSessionHasNoErrors();
        $this->travel(18)->hours();
        $this->decide($this->ask($this->cement, '20', $this->forSite('B01')), '20')->assertSessionHasNoErrors();
        $this->assertSame(['20', '20', '0', '0'], $this->kept());
        $this->assertSame([null, ['20', '0', '0', '20']], [$this->given($done), $this->given($wall)]);
        $this->travel(3)->hours();
        $this->approve($report->refresh())->assertSessionHasNoErrors();
        $this->assertSame([null, ['20', '0', '0', '20']], [$this->given($done), $this->given($wall)]);
        $this->assertSame([], $this->unread('storekeeper', 'reserve'));
    }

    /** Bina 01 has asked for 50 bags for a work that goes on, and then this work ends early: with less volume, or because it leaves the schedule. */
    #[TestWith(['closeWork'])]
    #[TestWith(['leave'])]
    public function test_what_was_asked_for_a_work_that_ends_early_is_there_for_the_others(string $how): void
    {
        $first = $this->needing('B01', '40', '2027-02-22');
        $this->bring($this->cement, '20');
        $this->issue('B01', '20');
        $this->travelTo('2027-02-22 18:00');
        $this->day('B01', [[$first->line()->sole(), '20']], [[$this->cement, '20']]);
        $second = $this->needing('B02', '50', '2027-03-15');
        $this->travelTo('2027-02-24 10:00');
        $order = $this->buy([[$this->toBuy('B01', '50'), '50', '10']], ['expected_on' => '2027-02-25']);
        $this->travelTo('2027-02-25 10:00');
        $this->comes($order, '50');
        $this->assertSame([['50', '50', '0', '0'], []], [$this->kept(), $this->unread('storekeeper', 'reserve')]);
        $this->travelTo('2027-02-26 10:00');
        $this->{$how}($first)->assertSessionHasNoErrors();
        if ($how === 'leave') {
            $this->approveSchedule('Lazım deyil')->assertSessionHasNoErrors();
        }
        $this->assertNull($this->given($first));
        $this->assertSame([['50', '50', '0', '0'], 1], [$this->given($second), count($this->unread('storekeeper', 'reserve'))]);
    }

    /** Bina 01 has asked for 20 bags for its wall. A new version of the estimate does not have this wall any more, so nobody builds it. */
    public function test_what_was_asked_for_a_work_that_has_left_the_estimate_is_there_for_the_others(): void
    {
        $dropped = $this->needing('B01', '20', '2027-03-08');
        $wall = $this->needing('B02', '20', '2027-03-15');
        $this->bring($this->cement, '20');
        $this->travel(1)->hours();
        $this->decide($this->ask($this->cement, '20', $this->forSite('B01')), '20')->assertSessionHasNoErrors();
        $this->assertSame([['20', '20', '0', '0'], ['20', '0', '0', '20']], [$this->given($dropped), $this->given($wall)]);
        $this->travel(1)->days();
        $this->leaveOut($dropped->line()->sole());
        $this->assertTrue($dropped->line()->sole()->isRemoved());
        $this->assertNull($this->given($dropped));
        $this->assertSame(['20', '20', '0', '0'], $this->given($wall));
        $this->assertCount(1, $this->unread('storekeeper', 'reserve'));
    }

    /** The same, and it is the contract that changes: the customer does not want this wall any more. */
    public function test_what_was_asked_for_a_work_that_has_left_the_contract_is_there_for_the_others(): void
    {
        $this->signed(['starts_on' => '2027-02-22']);
        $dropped = $this->needing('B01', '20', '2027-03-08');
        $wall = $this->needing('B02', '20', '2027-03-15');
        $this->bring($this->cement, '20');
        $this->travel(1)->hours();
        $this->decide($this->ask($this->cement, '20', $this->forSite('B01')), '20')->assertSessionHasNoErrors();
        $this->assertSame([['20', '20', '0', '0'], ['20', '0', '0', '20']], [$this->given($dropped), $this->given($wall)]);
        $this->travel(1)->days();
        $this->changeInForce($dropped->line()->sole(), isOut: true);
        $this->assertTrue($dropped->line()->sole()->isRemoved());
        $this->assertNull($this->given($dropped));
        $this->assertSame(['20', '20', '0', '0'], $this->given($wall));
        $this->assertCount(1, $this->unread('storekeeper', 'reserve'));
    }

    /** The wall that the new version of the estimate has dropped was to begin first. Of the lorry of 30 m³ five are in it, as its report says that still waits for the manager. The rest is in the columns. */
    public function test_a_work_that_has_left_the_estimate_counts_no_more_concrete_than_its_report(): void
    {
        $concrete = $this->line('8', '1000', 'UM', ['kind' => 'material', 'name' => 'Beton', 'unit' => 'm³']);
        $wall = $this->needing('B01', '100', '2027-02-22', '21', $concrete, length: 12);
        $columns = $this->needing('B01', '100', '2027-03-01', '22', $concrete, length: 19);
        $this->travel(1)->days();
        $this->fill($report = $this->report('foreman', 'B01'), [[$wall->line()->sole(), '5']]);
        $this->post(route('reports.send', $report->id))->assertSessionHasNoErrors();
        $this->leaveOut($wall->line()->sole());
        $this->assertSame([null, '100'], [$this->given($wall), $this->given($columns)[0]]);
        $this->pour($this->startReceipt($this->ordered($concrete, '30', more: $this->forSite('B01'))), '30', ['B01' => '30']);
        $this->assertSame([null, '75'], [$this->given($wall), $this->given($columns)[0]]);
    }

    /** Two requests of Bina 01 for the same quantity: one is a leftover of its masonry, the other one is for the plaster and was written when the masonry was over. */
    public function test_the_news_of_a_leftover_says_which_request_it_is(): void
    {
        [$first, $second] = [$this->needing('B01', '50', '2027-02-22', '2'), $this->needing('B02', '80', '2027-03-08', '4')];
        $this->bring($this->cement, '100');
        $old = $this->ask($this->cement, '50', ['for_site_id' => $this->site('B01')]);
        $this->decide($old, '50')->assertSessionHasNoErrors();
        $this->travelTo('2027-02-22 18:00');
        $this->approve($this->reported([[$first->line()->sole(), '10']]))->assertSessionHasNoErrors();
        $this->closeWork($first)->assertSessionHasNoErrors();
        $this->travelTo('2027-02-23 09:00');
        $new = $this->ask($this->cement, '50', ['for_site_id' => $this->site('B01'), 'note' => 'Suvaq üçün', 'excess_reason' => 'Suvaq başlayır']);
        $this->decide($new, '50')->assertSessionHasNoErrors();
        [$told] = $this->unread('storekeeper', 'reserve');
        $this->assertStringContainsString("material sifarişi № {$old->request->number} üzrə 50 kisə", $told);
        $this->assertStringNotContainsString("№ {$new->request->number}", $told);
    }

    /** The step taken back and done again finds out by itself what the schedule had written down until then: a work was called finished, one has left the schedule and one the estimate. One has ended with its last report, and the last one goes on. */
    public function test_the_update_knows_which_works_had_ended(): void
    {
        [$finished, $left, $out, $done, $open] = array_map(fn (int $number) => $this->needing('B01', '20', '2027-02-22', (string) (20 + $number)), range(1, 5));
        $ends = fn (): array => array_map(fn (ScheduleTask $task) => $task->refresh()->over_at?->format('Y-m-d H:i'), [$finished, $left, $out, $done, $open]);
        $this->travelTo('2027-02-22 18:00');
        $this->day('B01', [[$finished->line()->sole(), '5'], [$left->line()->sole(), '5'], [$done->line()->sole(), '20']]);
        $this->travelTo('2027-02-23 10:00');
        $this->closeWork($finished)->assertSessionHasNoErrors();
        $this->travelTo('2027-02-24 10:00');
        $this->leave($left)->assertSessionHasNoErrors();
        $this->approveSchedule('Lazım deyil')->assertSessionHasNoErrors();
        $this->travelTo('2027-02-25 10:00');
        $this->leaveOut($out->line()->sole());
        $this->assertSame($known = ['2027-02-23 10:00', '2027-02-24 10:00', '2027-02-25 10:00', null, null], $ends());
        $this->travelTo('2027-02-26 10:00');
        $this->again();
        $this->assertSame($known, $ends());
    }

    /** 20 of the 100 bags were taken from the store and 40 had come before the update, and nobody had written down whose they are. Now 60 more come: the request lacks 40, and everything else is there for the next one. */
    public function test_a_request_that_was_half_served_before_the_update_keeps_no_more_than_it_lacks(): void
    {
        $this->bring($this->cement, '20');
        $this->decide($old = $this->ask($this->cement, '100', $this->forSite(null)), '20')->assertSessionHasNoErrors();
        $order = $this->buy([[$old, '80', '10']]);
        $this->comes($order, '40');
        $this->again();
        $free = fn (): string => qty(Kept::ofItem($this->cement, $this->project->id)->free());
        $this->assertSame('60', $free());
        $this->comes($order->refresh(), '60');
        $this->assertSame(['80', '40'], [$free(), $this->claim($old)]);
        // Nobody has let go of anything.
        $this->switchTo('buyer')->get(route('requests.show', $old->request_id))->assertOk()->assertDontSee('Sərbəst buraxılıb');
        $this->decide($this->ask($this->cement, '80', $this->forSite('B02')), '80')->assertSessionHasNoErrors();
    }

    private function again(): void
    {
        $update = require database_path('migrations/2026_12_26_000001_create_reserve_and_transfer_tables.php');
        $update->down();
        $this->assertFalse(Schema::hasTable('stock_reserves') || Schema::hasColumn('schedule_tasks', 'over_at'));
        $update->up();
    }
}
