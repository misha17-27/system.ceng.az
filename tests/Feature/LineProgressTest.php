<?php

namespace Tests\Feature;

use App\Models\ScheduleTask;
use App\Support\Schedule\LineProgress;
use App\Support\Schedule\Schedule;
use App\Support\Schedule\Workdays;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\ChecksSchedule;
use Tests\TestCase;

/** A report knows the line of the estimate and not the work. So whose is what has been done if the line is divided, if it was begun before it was planned, or if the plan changes on the way? */
class LineProgressTest extends TestCase
{
    use ChecksSchedule, RefreshDatabase;

    /** @return list<string> how much each of them has, of how much, and how it goes */
    private function have(ScheduleTask ...$tasks): array
    {
        return array_map(fn (ScheduleTask $task) => box(($work = $this->going($task))->done).'/'.box($work->quantity)." {$work->state()}", $tasks);
    }

    // ---- a divided line

    /** Two wings go on at the same time. One of them ends with less than was planned, and it stays so whatever the other one does. */
    public function test_a_closed_work_stays_closed_when_its_line_goes_on(): void
    {
        $line = $this->work('5', '300');
        [$left, $right] = [$this->planned($line, '150', '2027-03-01', '2027-03-06', ['title' => 'Sol qanad']), $this->planned($line, '150', '2027-03-01', '2027-03-06', ['title' => 'Sağ qanad'])];
        $this->approveSchedule()->assertSessionHasNoErrors();
        $this->travelTo('2027-03-03 08:00');
        // In two days of six 50 should be done in each of them, and that is what is there.
        $this->approve($this->reported([[$line, '100']], daysAgo: 1));
        $this->assertSame(['50/150 working', '50/150 working'], $this->have($left, $right));
        $this->closeWork($right)->assertSessionHasNoErrors();
        $this->assertSame(['50/150 working', '50/50 done'], $this->have($left, $right));
        $this->travelTo('2027-03-09 08:00');
        $this->assertSame(['50/150 late', '50/50 done'], $this->have($left, $right));
        $this->approve($this->reported([[$line, '100']], daysAgo: 1));
        $this->assertSame(['150/150 done', '50/50 done'], $this->have($left, $right));
        // The last 100 are not planned yet.
        $rest = $this->inForce($line, '100', '2027-03-10', '2027-03-13', ['title' => 'Qalan hissə']);
        $this->assertSame(['150/150 done', '50/50 done', '0/100 new'], $this->have($left, $right, $rest));
        $this->assertSame(['2027-03-02', '2027-03-02', '2027-03-08', null], [$this->going($left)->begunOn(), $this->going($right)->finishedOn(), $this->going($left)->finishedOn(), $this->going($rest)->begunOn()]);
    }

    /** Nobody can say on which floor it was done. As long as the line as a whole goes by the plan none of them is late, and time alone moves nothing from one to the other. */
    public function test_nobody_is_late_while_the_line_goes_by_the_plan(): void
    {
        $line = $this->work('5', '300');
        [$left, $right] = [$this->planned($line, '150', '2027-03-01', '2027-03-06', ['title' => 'Sol qanad']), $this->planned($line, '150', '2027-03-01', '2027-03-06', ['title' => 'Sağ qanad'])];
        $this->approveSchedule()->assertSessionHasNoErrors();
        $this->travelTo('2027-03-02 08:00');
        // 25 a day are planned for each of them.
        $this->approve($this->reported([[$line, '150']], daysAgo: 1));
        foreach (['2027-03-02', '2027-03-03', '2027-03-04'] as $day) {
            $this->travelTo("{$day} 08:00");
            $this->assertSame(['125/150 working', '25/150 working'], $this->have($left, $right), $day);
        }
        $this->travelTo('2027-03-05 08:00');
        // 200 should be done and 150 are: so two days are lost, and not the three that the right one would lack alone.
        $this->assertSame(['125/150 working', '25/150 behind'], $this->have($left, $right));
        $this->assertSame([0, 2], [$this->going($left)->delay(), $this->going($right)->delay()]);
        $this->approve($this->reported([[$line, '50']], daysAgo: 1));
        $this->assertSame(['125/150 working', '75/150 working'], $this->have($left, $right));
        $this->travelTo('2027-03-08 08:00');
        $this->assertSame(['125/150 late', '75/150 late'], $this->have($left, $right));
    }

    /** What the first brigade has not done is given to the second one. Nothing of what is done goes with it. */
    public function test_the_rest_of_a_closed_work_goes_to_another_one(): void
    {
        [$line, $paint] = [$this->work('5', '300'), $this->work('6', '100', more: ['name' => 'Boya'])];
        $first = $this->planned($line, '300', '2027-03-01', '2027-03-11', ['title' => 'Birinci briqada']);
        $after = $this->planned($paint, '100', '2027-03-12', '2027-03-13');
        $this->after($after, $first)->assertSessionHasNoErrors();
        $this->approveSchedule()->assertSessionHasNoErrors();
        $this->travelTo('2027-03-04 08:00');
        $this->approve($this->reported([[$line, '90']], daysAgo: 1));
        $this->closeWork($first)->assertSessionHasNoErrors();
        $second = $this->inForce($line, '210', '2027-03-04', '2027-03-11', ['title' => 'İkinci briqada']);
        $this->assertSame(['90/90 done', '0/210 new'], $this->have($first, $second));
        $this->travelTo('2027-03-06 08:00');
        $this->assertSame(['90/90 done', '0/210 unbegun'], $this->have($first, $second));
        // 30 a day are planned for it, and two days have passed.
        $this->approve($this->reported([[$line, '60']], daysAgo: 1));
        $this->assertSame(['90/90 done', '60/210 working'], $this->have($first, $second));
        // The first one is over, so what waited for it may begin.
        $this->change($after, ['starts_on' => '2027-03-08', 'ends_on' => '2027-03-09'])->assertSessionHasNoErrors();
    }

    /** The first floor is put off until the second one is done. What is done on it stays there. */
    public function test_a_work_that_is_put_off_keeps_what_is_done(): void
    {
        $line = $this->work('5', '300');
        [$first, $second] = [$this->planned($line, '150', '2027-03-01', '2027-03-06', ['title' => '1-ci mərtəbə']), $this->planned($line, '150', '2027-03-08', '2027-03-13', ['title' => '2-ci mərtəbə'])];
        $this->approveSchedule()->assertSessionHasNoErrors();
        $this->travelTo('2027-03-05 08:00');
        $this->approve($this->reported([[$line, '100']], daysAgo: 1));
        $this->change($first, ['starts_on' => '2027-03-15', 'ends_on' => '2027-03-17'])->assertSessionHasNoErrors();
        $this->change($second, ['starts_on' => '2027-03-05', 'ends_on' => '2027-03-11'])->assertSessionHasNoErrors();
        $this->assertSays(['görülüb: 100 m²'], $this->page('schedule.review', $this->project->id));
        $this->approveSchedule('Əvvəlcə 2-ci mərtəbə')->assertSessionHasNoErrors();
        $this->assertSame(['100/150 working', '0/150 new'], $this->have($first, $second));
        // 50 are left for the three days after the break, and nothing is planned before.
        $this->assertNumbers(['0', '16.6667', '50'], [($work = $this->going($first))->on(Workdays::number('2027-03-13')), $work->on(Workdays::number('2027-03-15')), $work->quantity->minus($work->plannedBy(Workdays::number('2027-03-13')))]);
        $this->travelTo('2027-03-06 08:00');
        $this->approve($this->reported([[$line, '25']], daysAgo: 1));
        $this->assertSame(['100/150 working', '25/150 working'], $this->have($first, $second));
        // A half of it was a mistake. Nobody expects it before the 15th.
        $report = fn (string $was, string $is) => DB::table('report_works')->where('quantity', $was)->update(['quantity' => $is]);
        $report('100', '50');
        $this->assertSame(['75/150 working', '0/150 unbegun'], $this->have($first, $second));
        $this->travelTo('2027-03-15 08:00');
        $this->assertSame('75/150 working', $this->have($first)[0]);
        $this->travelTo('2027-03-16 08:00');
        $this->assertSame('75/150 behind', $this->have($first)[0]);
        // Nothing of it was true: it is a work that begins on the 15th.
        array_map($report, ['50', '25'], ['0', '0']);
        $this->assertSame('0/150 unbegun', $this->have($first)[0]);
        $this->travelTo('2027-03-15 08:00');
        $this->assertSame('0/150 new', $this->have($first)[0]);
    }

    /** The manager adds a brigade and moves its last day while reports wait. Every volume stays with the work that had it, and what is approved does not become what waits. */
    public function test_an_approval_moves_nothing_from_one_work_to_another(): void
    {
        $second = $this->inForce($line = $this->work('5', '300'), '150', '2027-03-01', '2027-03-06', ['title' => 'İkinci briqada']);
        $this->travelTo('2027-03-01 19:00');
        $monday = $this->reported([[$line, '100']]);
        $first = $this->inForce($line, '100', '2027-03-01', '2027-03-02', ['title' => 'Birinci briqada']);
        $has = fn () => array_map(fn (ScheduleTask $task) => [box(($work = $this->going($task))->done), box($work->waiting)], [$first, $second]);
        $this->assertSame([['0', '0'], ['0', '100']], $has());
        $this->approve($monday)->assertSessionHasNoErrors();
        $this->assertSame([['0', '0'], ['100', '0']], $has());
        $this->travelTo('2027-03-02 19:00');
        $tuesday = $this->reported([[$line, '30']]);
        $this->assertSame([['0', '30'], ['100', '0']], $has());
        $this->change($first, ['ends_on' => '2027-03-03'])->assertSessionHasNoErrors();
        $this->approveSchedule('Bir gün artıq')->assertSessionHasNoErrors();
        $this->assertSame([['0', '30'], ['100', '0']], $has());
        $this->approve($tuesday)->assertSessionHasNoErrors();
        $this->assertSame([['30', '0'], ['100', '0']], $has());
    }

    /** A report comes after the plan was approved, for a day before that. It is divided by the plan like any other one. */
    public function test_a_late_report_for_a_day_before_the_approval_is_divided_by_the_plan(): void
    {
        $line = $this->work('5', '300');
        [$left, $right] = [$this->planned($line, '150', '2027-03-01', '2027-03-06', ['title' => 'Sol qanad']), $this->planned($line, '150', '2027-03-03', '2027-03-08', ['title' => 'Sağ qanad'])];
        $this->approveSchedule()->assertSessionHasNoErrors();
        $this->travelTo('2027-03-03 08:00');
        $this->approve($this->reported([[$line, '20']], daysAgo: 2));
        $this->change($right, ['ends_on' => '2027-03-09'])->assertSessionHasNoErrors();
        $this->approveSchedule('Bir gün artıq')->assertSessionHasNoErrors();
        $this->travelTo('2027-03-04 08:00');
        $this->approve($this->reported([[$line, '80']], daysAgo: 2));
        // By the 3rd it was three days of the left wing and one of the right one.
        $this->assertSame(['75/150 working', '25/150 working'], $this->have($left, $right));
        $this->assertSame(['2027-03-01', '2027-03-02'], [$this->going($left)->begunOn(), $this->going($right)->begunOn()]);
    }

    /** What was reported by mistake has neither a first nor a last day. */
    public function test_a_corrected_report_takes_back_the_days_as_well(): void
    {
        $line = $this->work('5', '300');
        [$long, $short] = [$this->planned($line, '110', '2027-02-27', '2027-03-11', ['title' => 'Divar']), $this->planned($line, '19', '2027-03-01', '2027-03-01', ['title' => 'Künc'])];
        $this->approveSchedule()->assertSessionHasNoErrors();
        $this->travelTo('2027-03-06 08:00');
        $this->approve($this->reported([[$line, '40']], daysAgo: 5));
        $this->approve($this->reported([[$line, '41']], daysAgo: 1));
        $days = fn () => array_map(fn (ScheduleTask $task) => [box(($work = $this->going($task))->done), $work->begunOn(), $work->finishedOn()], [$long, $short]);
        $this->assertSame([['62', '2027-03-01', null], ['19', '2027-03-01', '2027-03-01']], $days());
        $this->change($long, ['ends_on' => '2027-03-12'])->assertSessionHasNoErrors();
        $this->approveSchedule('Bir gün artıq')->assertSessionHasNoErrors();
        DB::table('report_works')->where('quantity', 41)->update(['quantity' => '1']);
        $this->assertSame([['41', '2027-03-01', null], ['0', null, null]], $days());
    }

    /** What a work has done that leaves the schedule is not done by another one. */
    public function test_a_work_that_leaves_takes_along_what_it_has_done(): void
    {
        $line = $this->work('5', '400');
        [$first, $second] = [$this->planned($line, '150', '2027-03-01', '2027-03-03', ['title' => '1-ci mərtəbə']), $this->planned($line, '150', '2027-03-04', '2027-03-06', ['title' => '2-ci mərtəbə'])];
        $this->approveSchedule()->assertSessionHasNoErrors();
        $this->travelTo('2027-03-04 08:00');
        $this->approve($this->reported([[$line, '150']], daysAgo: 1));
        $this->assertSame(['150/150 done', '0/150 new'], $this->have($first, $second));
        $this->leave($first)->assertSessionHasNoErrors();
        $this->approveSchedule('Bitib, lazım deyil')->assertSessionHasNoErrors();
        $this->assertSame(['0/150 new'], $this->have($second));
        $this->travelTo('2027-03-08 08:00');
        $this->assertSame(['0/150 late'], $this->have($second));
        $this->assertNumbers(['150'], [(new Schedule($this->project->fresh()))->line($line->id)->loose()]);
        // It was written once more, with its real days: then it has it again.
        $this->assertSays(['Artıq görülüb, amma qrafikdə yoxdur: 150 m²'], $this->page('schedule.create', [$this->project->id, 'movqe' => $line->ref()]));
        $again = $this->inForce($line, '140', '2027-03-01', '2027-03-03', ['title' => '1-ci mərtəbə']);
        $this->assertSame(['0/150 late', '140/140 done'], $this->have($second, $again));
        $this->assertNumbers(['10'], [(new Schedule($this->project->fresh()))->line($line->id)->loose()]);
    }

    /** The manager takes a work out and writes it once more, or makes it bigger. What is done of it is not lost. */
    public function test_a_work_written_anew_has_what_was_done(): void
    {
        [$roof, $walls] = [$this->work('5', '300'), $this->work('6', '300')];
        [$old, $small] = [$this->planned($roof, '100', '2027-03-01', '2027-03-06'), $this->planned($walls, '100', '2027-03-01', '2027-03-06')];
        $this->approveSchedule()->assertSessionHasNoErrors();
        $this->travelTo('2027-03-04 08:00');
        $this->approve($this->reported([[$roof, '60'], [$walls, '120']], daysAgo: 1));
        $this->assertSame(['60/100 working', '100/100 done'], $this->have($old, $small));
        $this->leave($old)->assertSessionHasNoErrors();
        $new = $this->planned($roof, '100', '2027-03-01', '2027-03-09', ['title' => 'Dam, yeni briqada']);
        $this->change($small, ['quantity' => '150', 'ends_on' => '2027-03-09'])->assertSessionHasNoErrors();
        $this->assertSays(['görülüb: 60 m²', 'görülüb: 120 m²'], $this->page('schedule.review', $this->project->id));
        $this->approveSchedule('Yeni briqada')->assertSessionHasNoErrors();
        $this->assertSame(['60/100 working', '120/150 working'], $this->have($new, $small));
        $this->assertNumbers(['0', '0'], [($schedule = new Schedule($this->project->fresh()))->line($roof->id)->loose(), $schedule->line($walls->id)->loose()]);
        // One that begins later has nothing of it.
        $this->leave($new)->assertSessionHasNoErrors();
        $later = $this->inForce($roof, '100', '2027-03-05', '2027-03-09', ['title' => 'Damın qalanı']);
        $this->assertSame(['0/100 new'], $this->have($later));
        $this->assertNumbers(['60'], [(new Schedule($this->project->fresh()))->line($roof->id)->loose()]);
    }

    /** The manager changes the plan in the evening, before the report of the day is approved. */
    public function test_a_report_that_waits_does_not_open_a_closed_work_again(): void
    {
        $line = $this->work('5', '300');
        [$first, $second] = [$this->planned($line, '100', '2027-03-01', '2027-03-03', ['title' => 'Sol qanad']), $this->planned($line, '150', '2027-03-04', '2027-03-09', ['title' => 'Sağ qanad'])];
        $this->approveSchedule()->assertSessionHasNoErrors();
        $this->travelTo('2027-03-04 08:00');
        $this->approve($this->reported([[$line, '60']], daysAgo: 1));
        $this->closeWork($first)->assertSessionHasNoErrors();
        $this->travelTo('2027-03-04 19:00');
        $report = $this->reported([[$line, '40']]);
        $this->assertNumbers(['0', '40'], [$this->going($second)->done, $this->going($second)->waiting]);
        // Of these 40 only 25 fit into the new plan. The other 15 belong to nobody, and nothing of them is approved.
        $this->change($second, ['quantity' => '25'])->assertSessionHasNoErrors();
        $this->approveSchedule('Həcm azaldı')->assertSessionHasNoErrors();
        $this->assertSame(['60/60 done', '0/25 working'], $this->have($first, $second));
        $this->assertNumbers(['25'], [$this->going($second)->waiting]);
        $this->assertSame([[null, 15, 0], [$first->id, 60, 60], [$second->id, 25, 0]], DB::table('schedule_shares')->orderBy('task_id')->get()->sortBy(fn ($row) => $row->task_id ?? LineProgress::OUTSIDE)->map(fn ($row) => [$row->task_id, (int) $row->quantity, (int) $row->approved])->values()->all());
        $this->approve($report)->assertSessionHasNoErrors();
        $this->assertSame(['60/60 done', '25/25 done'], $this->have($first, $second));
        // Without that report nobody has done anything on the second one, and the first one is as it was.
        $report->forceFill(['status' => 'returned'])->save();
        $this->assertSame(['60/60 done', '0/25 new'], $this->have($first, $second));
        $this->assertNumbers(['0'], [$this->going($second)->waiting]);
    }

    // ---- a project that goes on already when its schedule is written

    /** 200 of 300 are done before anybody plans. Whether the rest is planned or all of it, the system knows what is done. */
    public function test_a_line_that_was_begun_before_it_was_planned(): void
    {
        [$a, $b, $c] = [$this->work('1', '300'), $this->work('2', '300'), $this->work('3', '300')];
        $said = 'İş artıq başlayıbsa, həcmi olduğu kimi saxlayın: sistem hesabatlarda görülən hissəni özü nəzərə alacaq.';
        $this->assertStringNotContainsString($said, $this->page('schedule.load', $this->project->id));
        $this->approve($this->reported([[$a, '200'], [$b, '200'], [$c, '200']], daysAgo: 2))->assertSessionHasNoErrors();
        foreach ([$a, $b, $c] as $line) {
            $this->assertSays(['Hələ qrafikə yazılmayıb: 300 m². Artıq görülüb, amma qrafikdə yoxdur: 200 m². Bütün həcmi və ya yalnız qalan hissəni yaza bilərsiniz: sistem görülən işi nəzərə alacaq.'], $this->page('schedule.create', [$this->project->id, 'movqe' => $line->ref()]));
        }
        $this->assertStringNotContainsString('Artıq görülüb', $this->page('schedule.create', [$this->project->id, 'movqe' => $this->work('4', '10')->ref()]));
        $this->assertSays([$said], $this->page('schedule.load', $this->project->id));
        $rest = $this->planned($a, '100', '2027-03-01', '2027-03-06');
        $whole = $this->planned($b, '300', '2027-03-01', '2027-03-06');
        // With the day on which it really began.
        $real = $this->planned($c, '300', '2027-02-15', '2027-03-06');
        $review = $this->page('schedule.review', $this->project->id);
        $this->assertSays(['100 m², 01.03.2027 – 06.03.2027 əvvəl görülən 200 m² bu işə daxil deyil', '300 m², 01.03.2027 – 06.03.2027 görülüb: 200 m²', '300 m², 15.02.2027 – 06.03.2027 görülüb: 200 m²'], $review);
        $this->approveSchedule()->assertSessionHasNoErrors();
        $this->assertSame(['0/100 new', '200/300 working', '200/300 working'], $this->have($rest, $whole, $real));
        $this->assertSays(['Planın icrası hələ başlamamalıdır'], $this->page('schedule.show', $rest->id));
        $this->travelTo('2027-03-01 08:00');
        $this->assertSays(['Planın icrası bu gün başlamalıdır'], $this->page('schedule.show', $rest->id));
        // Nothing has been done since then: all of them are late, and none of them seems to be done.
        $this->travelTo('2027-03-03 08:00');
        $this->assertSame(['0/100 unbegun', '200/300 behind', '200/300 behind'], $this->have($rest, $whole, $real));
        $this->assertNumbers(['33.3333', '233.3333'], [$this->going($rest)->planned(), $this->going($whole)->planned()]);
        $this->approve($this->reported([[$a, '100'], [$b, '100'], [$c, '100']], daysAgo: 1));
        $this->assertSame(['100/100 done', '300/300 done', '300/300 done'], $this->have($rest, $whole, $real));
    }

    /** 100 were done before the plan. They finish nothing of it, whatever is approved later. */
    public function test_a_work_begins_and_ends_with_its_own_volume(): void
    {
        $line = $this->work('5', '300');
        $this->approve($this->reported([[$line, '100']], daysAgo: 2));
        [$first, $second] = [$this->planned($line, '100', '2027-03-01', '2027-03-03', ['title' => '1-ci mərtəbə']), $this->planned($line, '100', '2027-03-04', '2027-03-06', ['title' => '2-ci mərtəbə'])];
        $this->approveSchedule()->assertSessionHasNoErrors();
        $this->travelTo('2027-03-04 08:00');
        foreach ([3 => '60', 2 => '30', 1 => '10'] as $daysAgo => $volume) {
            $this->approve($this->reported([[$line, $volume]], daysAgo: $daysAgo));
        }
        $days = fn () => [$this->going($first)->begunOn(), $this->going($first)->finishedOn(), $this->going($second)->begunOn()];
        $this->assertSame(['2027-03-01', '2027-03-03', null], $days());
        $this->change($second, ['ends_on' => '2027-03-08'])->assertSessionHasNoErrors();
        $this->approveSchedule('2-ci mərtəbə gec bitəcək')->assertSessionHasNoErrors();
        $this->assertSame(['100/100 done', '0/100 new'], $this->have($first, $second));
        $this->assertSame(['2027-03-01', '2027-03-03', null], $days());
    }

    /** A part of what was done before does not fit beside the plan: so it belongs to it. */
    public function test_what_does_not_fit_beside_the_plan_belongs_to_it(): void
    {
        $line = $this->work('5', '300');
        $this->approve($this->reported([[$line, '200']], daysAgo: 2));
        $task = $this->inForce($line, '250', '2027-03-01', '2027-03-06');
        $this->assertSame(['150/250 working'], $this->have($task));
        // It becomes smaller, and what is done of it stays.
        $this->change($task, ['quantity' => '160'])->assertSessionHasNoErrors();
        $this->approveSchedule('Az')->assertSessionHasNoErrors();
        $this->assertSame(['150/160 working'], $this->have($task));
        // It becomes as big as the whole line again: then everything is its own.
        $this->change($task, ['quantity' => '300'])->assertSessionHasNoErrors();
        $this->approveSchedule('Çox')->assertSessionHasNoErrors();
        $this->assertSame(['200/300 working'], $this->have($task));
        // The rest of a line is planned in the end: so what was done before belongs to it, and not to the work that goes on.
        $floor = $this->work('7', '200');
        $this->approve($this->reported([[$floor, '50']], daysAgo: 4));
        $begun = $this->inForce($floor, '100', '2027-02-23', '2027-02-26');
        $this->travelTo('2027-02-24 08:00');
        $this->approve($this->reported([[$floor, '40']], daysAgo: 1));
        $last = $this->inForce($floor, '100', '2027-03-01', '2027-03-06');
        $this->assertSame(['40/100 working', '50/100 working'], $this->have($begun, $last));
        // The new estimate has less of another line: beside its plan there is less room than before.
        $other = $this->work('6', '300');
        $this->approve($this->reported([[$other, '50']], daysAgo: 5));
        $walls = $this->inForce($other, '180', '2027-03-01', '2027-03-06');
        $this->assertSame(['0/180 new'], $this->have($walls));
        $other->forceFill(['quantity' => '200'])->save();
        $this->change($walls, ['ends_on' => '2027-03-09'])->assertSessionHasNoErrors();
        $this->assertSays(['görülüb: 30 m²'], $this->page('schedule.review', $this->project->id));
        $this->approveSchedule('Smeta azaldı')->assertSessionHasNoErrors();
        $this->assertSame(['30/180 working'], $this->have($walls));
    }

    // ---- the plan of the days

    /** Once the plan is changed, the days that have passed say what was done on them, and the rest is divided between the days that are left. */
    public function test_a_plan_changed_on_the_way_is_never_above_its_volume(): void
    {
        [$roof, $walls] = [$this->work('5', '300'), $this->work('6', '100')];
        [$longer, $smaller] = [$this->planned($roof, '300', '2027-03-01', '2027-03-11'), $this->planned($walls, '100', '2027-03-01', '2027-03-13')];
        $this->approveSchedule()->assertSessionHasNoErrors();
        $this->travelTo('2027-03-04 08:00');
        $this->approve($this->reported([[$roof, '90'], [$walls, '80']], daysAgo: 1));
        $this->change($longer, ['ends_on' => '2027-03-13'])->assertSessionHasNoErrors();
        $this->change($smaller, ['quantity' => '80'])->assertSessionHasNoErrors();
        $this->approveSchedule('Dəyişiklik')->assertSessionHasNoErrors();
        $on = fn (ScheduleTask $task, string $day) => $this->going($task)->on(Workdays::number("2027-03-{$day}"));
        $this->assertNumbers(['30', '30', '30', '23.3333', '23.3333'], [$on($longer, '01'), $on($longer, '02'), $on($longer, '03'), $on($longer, '04'), $on($longer, '13')]);
        $this->assertNumbers(['300', '80'], [$this->going($longer)->plannedBy(Workdays::number('2027-03-20')), $this->going($smaller)->plannedBy(Workdays::number('2027-03-20'))]);
        $this->assertSays(['Bu günün planı: 30 m²'], $this->schedule('teqvim', more: ['ay' => '2027-03', 'gun' => '2027-03-01']));
        $this->travelTo('2027-03-11 08:00');
        $this->assertSame(['80/80 done'], $this->have($smaller));
        $this->assertNumbers(['80', '100', '0', '0'], [($work = $this->going($smaller))->planned(), $work->percent(), $work->lag(), $on($smaller, '12')]);
    }

    /** The report of today is in it already, so the rest begins tomorrow. It is the same whether that report is approved or still waits. */
    public function test_a_plan_changed_in_the_evening_goes_on_tomorrow(): void
    {
        $task = $this->inForce($line = $this->work('5', '200'), '100', '2027-03-01', '2027-03-04');
        $this->travelTo('2027-03-02 19:00');
        $this->approve($this->reported([[$line, '25']], daysAgo: 1));
        $report = $this->reported([[$line, '30']]);
        $this->change($task, ['quantity' => '110'])->assertSessionHasNoErrors();
        $this->approveSchedule('Bir az çox')->assertSessionHasNoErrors();
        $on = fn (string $day) => $this->going($task)->on(Workdays::number($day));
        $this->assertNumbers(['27.5', '27.5', '27.5', '27.5'], array_map($on, ['2027-03-01', '2027-03-02', '2027-03-03', '2027-03-04']));
        $this->assertSame(['25/110 working'], $this->have($task));
        $this->approve($report)->assertSessionHasNoErrors();
        $this->assertSame(['55/110 working'], $this->have($task));
    }

    /** The evening report of the last day may not be the only one. What is missing then is late in the morning. */
    public function test_the_last_day_is_over_when_it_is_over(): void
    {
        $task = $this->inForce($line = $this->work('5', '300'), '300', '2027-03-01', '2027-03-06');
        $this->travelTo('2027-03-06 19:00');
        $this->approve($this->reported([[$line, '245']], daysAgo: 1));
        $report = $this->reported([[$line, '50']]);
        $this->assertSame(['245/300 working'], $this->have($task));
        $this->approve($report)->assertSessionHasNoErrors();
        $this->assertSame(['295/300 working'], $this->have($task));
        $this->assertSame([0, []], [$this->going($task)->delay(), $this->told('foreman')]);
        $this->travelTo('2027-03-08 07:00');
        $this->assertSame(['295/300 late'], $this->have($task));
        $this->assertSame([1, '08.03.2027'], [$this->going($task)->delay(), $this->going($task)->endsOn()->format('d.m.Y')]);
        // The report of today is in, and 3 are still left for tomorrow.
        $this->travelTo('2027-03-08 19:00');
        $this->reported([[$line, '2']]);
        $this->assertSame([2, '09.03.2027'], [$this->going($task)->delay(), $this->going($task)->endsOn()->format('d.m.Y')]);
    }

    /** A door is there or it is not: nobody can hang a third of it, so nobody is late with it. */
    public function test_whole_pieces_are_expected_only_when_they_are_due(): void
    {
        $doors = $this->planned($this->work('5', '4', more: ['name' => 'Qapı', 'unit' => 'ədəd']), '4', '2027-03-01', '2027-03-13');
        $set = $this->planned($this->work('6', '1', more: ['name' => 'Lövhə', 'unit' => 'dəst']), '1', '2027-03-01', '2027-03-13');
        $roof = $this->planned($this->work('7', '4'), '4', '2027-03-01', '2027-03-13');
        // Whoever divides five of them by two writes two and a half.
        $half = $this->planned($this->work('8', '5', more: ['name' => 'Pəncərə', 'unit' => 'dəst']), '2.5', '2027-03-01', '2027-03-13');
        $this->approveSchedule()->assertSessionHasNoErrors();
        $this->travelTo('2027-03-02 08:00');
        $this->assertSame(['0/4 new', '0/1 new', '0/4 unbegun'], $this->have($doors, $set, $roof));
        $this->assertSame([0, 1], [$this->going($doors)->delay(), $this->going($roof)->delay()]);
        $this->assertSays(['Planın icrası hələ bitən hissə olmamalıdır'], $this->page('schedule.show', $doors->id));
        $this->assertSays(['Qapı İş davam edir'], preg_replace('/\s+/u', ' ', $this->schedule('teqvim', more: ['ay' => '2027-03', 'gun' => '2027-03-02'])));
        // One door every three days.
        $this->travelTo('2027-03-04 08:00');
        $this->assertNumbers(['1', '1'], [$this->going($doors)->planned(), $this->going($roof)->planned()]);
        $this->assertSame(['0/4 unbegun', '0/1 new'], $this->have($doors, $set));
        $this->approve($this->reported([[$doors->line, '1']], daysAgo: 1));
        $this->travelTo('2027-03-06 08:00');
        $this->assertSame(['1/4 working'], $this->have($doors));
        $this->assertSame([0, '2027-03-13'], [$this->going($doors)->delay(), $this->going($doors)->endsOn()->format('Y-m-d')]);
        $this->travelTo('2027-03-08 08:00');
        $this->assertSame(['1/4 behind', '0/1 new'], $this->have($doors, $set));
        $this->travelTo('2027-03-15 08:00');
        $this->approve($this->reported([[$half->line, '2']], daysAgo: 2));
        $this->assertSame(['1/4 late', '0/1 late', '2/2,5 late'], $this->have($doors, $set, $half));
    }
}
