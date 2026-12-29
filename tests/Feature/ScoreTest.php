<?php

namespace Tests\Feature;

use App\Models\DailyReport;
use App\Models\Preparation;
use App\Models\Task;
use App\Support\Control\Duties;
use App\Support\Control\Mark;
use App\Support\Control\Score;
use App\Support\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\BuildsProject;
use Tests\TestCase;

/** How the score of a person comes about, and who sees what of it. It is December 2026: the 1st is a Tuesday, and the 6th, 13th and 20th are Sundays. */
class ScoreTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-30 08:00');
        $this->buildProject();
        // Nobody has to report until a test says so.
        $this->project->update(['status' => 'preparing']);
    }

    /** From this day on every foreman of the project has to report. */
    private function reportsSince(string $day): void
    {
        $this->travelTo("2026-12-{$day} 07:00");
        $this->project->update(['status' => 'active']);
        Duties::sync();
    }

    /** @param string $sent the day and the hour, "19 18:00" */
    private function sendReport(string $day, string $sent, string $who = 'foreman', string $site = 'B01'): DailyReport
    {
        $this->travelTo("2026-12-{$sent}");
        $report = $this->report($who, $site, ['work_date' => "2026-12-{$day}", 'idle_reason' => 'Yağış yağıb']);
        $this->send($report);

        return $report->refresh();
    }

    private function send(DailyReport $report): void
    {
        $this->switchTo($report->user)->post(route('reports.send', $report->id))->assertSessionHasNoErrors();
        $this->assertSame('sent', $report->fresh()->status);
    }

    private function sendBack(DailyReport $report): void
    {
        $this->switchTo('manager')->post(route('reports.back', $report->id), ['reason' => 'Foto yoxdur'])->assertSessionHasNoErrors();
        $this->assertSame('returned', $report->fresh()->status);
    }

    /** The report was about another day, or the volume in it was wrong: its author or the manager writes it anew. */
    private function correct(DailyReport $report, string $who, ?string $day = null): DailyReport
    {
        $this->switchTo($who)->post(route('reports.correct', $report->id), ['reason' => 'Səhv yazılıb'])->assertSessionHasNoErrors();
        $new = DailyReport::where('corrects_id', $report->id)->sole();
        if ($day) {
            $this->put($page = route('reports.edit', $new->id), ['work_date' => "2026-12-{$day}", 'weather' => 'clear', 'workers' => '12', 'idle_reason' => 'Yağış yağıb', 'version' => $this->versionOf($page)])->assertSessionHasNoErrors();
        }
        $this->send($new);

        return $new;
    }

    /** What the pages count at ten in the morning of this day for this period. */
    private function score(string $today, string $who = 'foreman', string $from = '01', string $to = '31'): Score
    {
        $this->travelTo("2026-12-{$today} 10:00");
        $id = $this->people[$who]->id;

        return Score::of([$id], "2026-12-{$from}", "2026-12-{$to}")[$id];
    }

    /** @return array<string, string> the newest day first: the mark of its reports and the reason */
    private function days(Score $score): array
    {
        return collect($score->marks)->where('kind', 'report')->mapWithKeys(fn (Mark $mark) => [substr($mark->day, 8).'.12' => trim(['0', '½', '1'][$mark->halves]." {$mark->why}")])->all();
    }

    /** @return array{?string, ?string} when it was sent for the first and for the last time */
    private function sendings(DailyReport $report): array
    {
        return array_map(fn (string $column) => $report->refresh()->$column?->format('Y-m-d H:i'), ['first_sent_at', 'sent_at']);
    }

    public function test_the_first_sending_is_written_down_once(): void
    {
        $draft = $this->report(more: ['work_date' => '2026-11-28']);
        $this->assertSame([null, null], $this->sendings($draft));
        $report = $this->sendReport('14', '14 17:00');
        $this->sendBack($report);
        $this->travelTo('2026-12-18 12:00');
        $this->send($report);
        $this->assertSame(['2026-12-14 17:00', '2026-12-18 12:00'], $this->sendings($report));
        // A correction is another report: it has not been sent yet, and later it says only when it was sent itself.
        $this->approve($report)->assertSessionHasNoErrors();
        $this->travelTo('2026-12-21 09:00');
        $this->switchTo('foreman')->post(route('reports.correct', $report->id), ['reason' => 'Səhv yazılıb'])->assertSessionHasNoErrors();
        $correction = DailyReport::where('corrects_id', $report->id)->sole();
        $this->assertSame([null, null], $this->sendings($correction));
        $this->send($correction);
        $this->assertSame(['2026-12-21 09:00', '2026-12-21 09:00'], $this->sendings($correction));
        $this->assertSame(['2026-12-14 17:00', '2026-12-18 12:00'], $this->sendings($report));
    }

    /** What people had written before the update knows only when it was sent for the last time. */
    public function test_reports_sent_before_the_update_stand_by_the_day_on_which_they_were_sent(): void
    {
        [$sent, $returned] = [$this->sendReport('15', '15 18:00'), $this->sendReport('16', '16 18:00')];
        $draft = $this->report(more: ['work_date' => '2026-12-14']);
        $this->sendBack($returned);
        $this->travelTo('2026-12-18 09:00');
        $this->send($returned);

        $update = require database_path('migrations/2026_12_28_000001_add_first_sent_at_to_daily_reports.php');
        $update->down();
        $this->assertFalse(Schema::hasColumn('daily_reports', 'first_sent_at'));
        $update->up();
        $this->assertSame([[null, null], ['2026-12-15 18:00', '2026-12-15 18:00'], ['2026-12-18 09:00', '2026-12-18 09:00']], array_map($this->sendings(...), [$draft, $sent, $returned]));
    }

    public function test_seven_in_time_two_late_and_one_missing_of_ten_reports_give_eighty(): void
    {
        $this->reportsSince('01');
        // Day of the work => day of the sending. Nothing comes for the 8th.
        foreach (['01' => '01', '02' => '03', '03' => '03', '04' => '07', '05' => '07', '07' => '07', '10' => '10', '09' => '11', '11' => '12'] as $day => $sent) {
            $this->sendReport($day, "{$sent} 18:00");
        }
        $score = $this->score('14');
        $this->assertSame(['11.12' => '1', '10.12' => '1', '09.12' => '½ 1 gün gec göndərilib', '08.12' => '0 göndərilməyib', '07.12' => '1', '05.12' => '1', '04.12' => '½ 2 gün gec göndərilib', '03.12' => '1', '02.12' => '1', '01.12' => '1'], $this->days($score));
        $this->assertSame([80, '9 / 10'], [$score->points(), $score->reported()]);
    }

    public function test_a_report_may_come_until_the_next_working_day_is_over(): void
    {
        $this->people['elvin'] = $this->person('elvin', [Role::Foreman]);
        $this->project->members()->attach($this->people['elvin']);
        $this->reportsSince('17');
        $this->sendReport('17', '18 23:59');
        $this->sendReport('18', '19 18:00');
        $this->sendReport('18', '20 09:00', 'elvin');
        $this->sendReport('17', '21 09:00', 'elvin');
        $this->sendReport('19', '21 23:59');
        $this->sendReport('19', '22 00:00', 'elvin');
        // What was done on a Saturday may be sent on Monday, but Sunday gives nobody a day more for the Friday.
        $this->assertSame(['19.12' => '1', '18.12' => '1', '17.12' => '1'], $this->days($this->score('22')));
        $this->assertSame(['19.12' => '½ 1 gün gec göndərilib', '18.12' => '½ 1 gün gec göndərilib', '17.12' => '½ 3 gün gec göndərilib'], $this->days($this->score('22', 'elvin')));
    }

    public function test_a_day_is_missed_only_when_its_report_can_no_longer_come_in_time(): void
    {
        $this->reportsSince('22');
        $this->assertSame([[], [], ['22.12' => '0 göndərilməyib']], array_map(fn (string $today) => $this->days($this->score($today)), ['22', '23', '24']));
        // On Sunday there is still time for the Saturday, and on Monday as well.
        $missed = ['24.12' => '0 göndərilməyib', '23.12' => '0 göndərilməyib', '22.12' => '0 göndərilməyib'];
        $this->assertSame([$missed, ['25.12' => '0 göndərilməyib'] + $missed, ['26.12' => '0 göndərilməyib', '25.12' => '0 göndərilməyib'] + $missed], array_map(fn (string $today) => $this->days($this->score($today)), ['26', '28', '29']));
    }

    public function test_yesterday_is_not_missing_yet_and_today_counts_as_soon_as_it_is_sent(): void
    {
        $this->reportsSince('01');
        foreach (['01', '02', '03', '04', '05', '07', '08', '09', '10'] as $day) {
            $this->sendReport($day, "{$day} 18:00");
        }
        $score = $this->score('12');
        $this->assertSame([100, '9 / 9'], [$score->points(), $score->reported()]);
        $this->sendReport('12', '12 11:00');
        $score = $this->score('12');
        $this->assertSame([100, '10 / 10'], [$score->points(), $score->reported()]);
        $score = $this->score('14');
        $this->assertSame([91, '10 / 11'], [$score->points(), $score->reported()]);
    }

    public function test_several_buildings_on_one_day_are_one_mark_and_the_worst_of_them_counts(): void
    {
        $this->reportsSince('14');
        $this->sendReport('14', '14 17:00');
        $this->sendBack($returned = $this->sendReport('14', '14 18:00', site: 'B02'));
        $this->sendReport('15', '15 17:00');
        // One of them is not finished: a report has come all the same.
        $this->report('foreman', 'B02', ['work_date' => '2026-12-15']);
        $this->sendReport('16', '16 17:00');
        $late = $this->sendReport('16', '19 17:00', site: 'B02');
        $score = $this->score('19');
        $this->assertSame(['17.12' => '0 göndərilməyib', '16.12' => '½ 2 gün gec göndərilib', '15.12' => '1', '14.12' => '½ geri qaytarılıb'], $this->days($score));
        $this->assertSame([[$late->id, 'Gündəlik hesabat, B02'], [$returned->id, 'Gündəlik hesabat, B02']], collect($score->marks)->where('halves', 1)->map(fn (Mark $mark) => [$mark->id, $mark->title])->values()->all());
    }

    public function test_a_report_that_was_sent_back_is_half_a_mark_whatever_became_of_it(): void
    {
        $this->reportsSince('14');
        $this->sendBack($inTime = $this->sendReport('14', '14 18:00'));
        $this->sendBack($late = $this->sendReport('15', '18 18:00'));
        $half = ['15.12' => '½ geri qaytarılıb', '14.12' => '½ geri qaytarılıb'];
        $this->assertSame($half, $this->days($this->score('18', to: '15')));
        array_map($this->send(...), [$inTime, $late]);
        $this->assertSame($half, $this->days($this->score('18', to: '15')));
        foreach ([$inTime, $late] as $report) {
            $this->approve($report)->assertSessionHasNoErrors();
        }
        $this->assertSame($half, $this->days($score = $this->score('18', to: '15')));
        $this->assertSame(2, $score->numbers()['returned']);
    }

    public function test_a_correction_of_an_approved_report_changes_no_mark(): void
    {
        $this->reportsSince('14');
        $reports = [$this->sendReport('14', '14 18:00'), $this->sendReport('15', '17 18:00')];
        $before = ['15.12' => '½ 1 gün gec göndərilib', '14.12' => '1'];
        $this->assertSame($before, $this->days($this->score('18', to: '15')));
        foreach ($reports as $report) {
            $this->approve($report)->assertSessionHasNoErrors();
            $this->sendBack($new = $this->correct($report, 'foreman'));
            $this->send($new);
            $this->approve($new)->assertSessionHasNoErrors();
        }
        $this->assertSame($before, $this->days($this->score('18', to: '15')));
    }

    /** Two reports were written for the wrong day. Corrected, they stand where they belong, and nobody is blamed for those days any more. */
    public function test_a_day_to_which_a_correction_has_moved_a_report_does_not_count(): void
    {
        $this->reportsSince('14');
        [$own, $other] = [$this->sendReport('16', '16 18:00'), $this->sendReport('17', '17 18:00')];
        array_map(fn (DailyReport $report) => $this->approve($report)->assertSessionHasNoErrors(), [$own, $other]);
        $this->assertSame(['17.12' => '1', '16.12' => '1', '15.12' => '0 göndərilməyib', '14.12' => '0 göndərilməyib'], $this->days($this->score('18')));
        // It is the report of the foreman, whoever corrects it.
        [$moved] = [$this->correct($own, 'foreman', '14'), $this->correct($other, 'manager', '15')];
        $this->assertSame(['17.12' => '1', '16.12' => '1'], $this->days($this->score('18')));
        // Sent back, it has moved nothing so far.
        $this->sendBack($moved);
        $this->assertSame(['17.12' => '1', '16.12' => '1', '14.12' => '0 göndərilməyib'], $this->days($this->score('18')));
        $this->send($moved);
        $this->approve($moved)->assertSessionHasNoErrors();
        $this->assertSame(['17.12' => '1', '16.12' => '1'], $this->days($this->score('18')));
        // And for the manager the correction of somebody else's report is no report.
        $this->assertSame([], $this->score('18', 'manager')->marks);
    }

    public function test_only_days_on_which_the_person_had_to_report_count(): void
    {
        $this->sendReport('14', '14 18:00');
        $this->reportsSince('16');
        $this->sendReport('16', '16 18:00');
        $this->sendReport('20', '20 18:00');
        $this->travelTo('2026-12-22 08:00');
        $this->project->update(['status' => 'handed']);
        Duties::sync();
        // Not the 14th, when nothing was expected yet, not Sunday, and not the 22nd, when the building had been handed over.
        $this->assertSame(['21.12' => '0 göndərilməyib', '19.12' => '0 göndərilməyib', '18.12' => '0 göndərilməyib', '17.12' => '0 göndərilməyib', '16.12' => '1'], $this->days($this->score('24')));
        $this->assertSame(['18.12' => '0 göndərilməyib', '17.12' => '0 göndərilməyib'], $this->days($this->score('24', from: '17', to: '18')));
    }

    public function test_tasks_and_preparations_belong_to_their_last_day(): void
    {
        $this->travelTo('2026-12-01 08:00');
        $due = fn (string $title, string $day) => $this->task(more: ['title' => $title, 'due_on' => "2026-12-{$day}"]);
        $ready = fn (string $title, string $day) => $this->preparation(more: ['title' => $title, 'planned_on' => "2026-12-{$day}"]);
        [$roof, $wall, , $early, $dropped] = [$due('Dam', '10'), $due('Divar', '10'), $due('Döşəmə', '11'), $due('Pəncərə', '14'), $due('Qapı', '10')];
        $due('Hasar', '14');
        [$water, $power, , $needless] = [$ready('Su', '10'), $ready('İşıq', '09'), $ready('Yol', '09'), $ready('Qaz', '08')];
        $done = function (string $day, Task ...$tasks): void {
            $this->travelTo("2026-12-{$day} 18:00");
            foreach ($tasks as $task) {
                $this->switchTo('foreman')->post(route('tasks.move', $task->id), ['action' => 'done'])->assertSessionHasNoErrors();
            }
        };
        $done('07', $early);
        $done('10', $roof);
        $this->finish($water)->assertSessionHasNoErrors();
        // It was ready on the 11th, and written down two days later.
        $done('13', $wall);
        $this->finish($power, ['done_on' => '2026-12-11'])->assertSessionHasNoErrors();
        $page = route('tasks.show', $dropped->id);
        $this->post(route('tasks.cancel', $dropped->id), ['reason' => 'x', 'version' => $this->switchTo('manager')->versionOf($page)])->assertSessionHasNoErrors();
        $page = route('preparations.show', $needless->id);
        $this->post(route('preparations.skip', $needless->id), ['reason' => 'x', 'version' => $this->switchTo('manager')->versionOf($page)])->assertSessionHasNoErrors();

        $said = fn (Score $score) => collect($score->marks)->map(fn (Mark $mark) => trim(substr($mark->day, 8).". {$mark->title} ".['0', '½', '1'][$mark->halves]." {$mark->why}"))->all();
        $marks = ['14. Pəncərə 1', '11. Döşəmə 0 görülməyib', '10. Dam 1', '10. Divar ½ 3 gün gec görülüb', '10. Su 1', '09. İşıq ½ 2 gün gec görülüb', '09. Yol 0 görülməyib'];
        // The last day of the fence is not over yet.
        $score = $this->score('14');
        $this->assertSame($marks, $said($score));
        $this->assertSame([57, ['days' => 0, 'sent' => 0, 'inTime' => 3, 'late' => 4, 'returned' => 0]], [$score->points(), $score->numbers()]);
        $this->assertSame(['14. Pəncərə 1', '14. Hasar 0 görülməyib', ...array_slice($marks, 1)], $said($this->score('15')));
        $this->assertSame(array_slice($marks, 1, 4), $said($this->score('15', from: '10', to: '11')));
        // Whoever has it now answers for it, until the day that stands there now.
        $this->assertSame([[], []], [$this->score('15', 'buyer')->marks, $this->score('15', 'manager')->marks]);
        Task::where('title', 'Döşəmə')->update(['assignee_id' => $this->people['buyer']->id, 'due_on' => '2026-12-20']);
        $this->assertSame([[], ['20. Döşəmə 0 görülməyib']], [$said($this->score('20', 'buyer')), $said($this->score('21', 'buyer'))]);
    }

    /** Five are done in time, the sixth in another project never was. */
    public function test_what_was_still_open_when_a_project_closed_is_nobodys_fault(): void
    {
        foreach (range(1, 5) as $number) {
            $this->switchTo('foreman')->post(route('tasks.move', $this->task(more: ['due_on' => '2026-12-05'])->id), ['action' => 'done'])->assertSessionHasNoErrors();
        }
        $this->project = $this->makeProject('Körpü');
        $this->project->members()->attach(array_column($this->people, 'id'));
        $this->task(more: ['due_on' => '2026-12-05']);
        $said = fn (Score $score) => [$score->points(), count($score->marks), $score->marks[0]->why];
        $this->assertSame([83, 6, 'görülməyib'], [$this->score('07')->points(), count($this->score('07')->marks), collect($this->score('07')->marks)->pluck('why')->filter()->implode(', ')]);
        $this->closeProject()->assertSessionHas('success');
        $this->assertSame([100, 5, ''], $said($this->score('07')));
    }

    public function test_from_five_marks_on_there_is_a_score_and_a_half_goes_up(): void
    {
        $points = function (int $whole, int $half, int $none = 0): ?int {
            $marks = [...array_fill(0, $whole, 2), ...array_fill(0, $half, 1), ...array_fill(0, $none, 0)];

            return (new Score(array_map(fn (int $halves) => new Mark('task', 1, '2026-12-01', $halves, '', 'Dam', 1), $marks)))->points();
        };
        $this->assertSame([null, null, 100, 90, 0], [$points(0, 0), $points(4, 0), $points(5, 0), $points(4, 1), $points(0, 0, 5)]);
        // Eight marks: 4½, 5½ and 6½ of them are 56,25, 68,75 and 81,25.
        $this->assertSame([56, 69, 81], [$points(4, 1, 3), $points(5, 1, 2), $points(6, 1, 1)]);
        // 12,5 and 87,5.
        $this->assertSame([13, 88], [$points(1, 0, 7), $points(7, 0, 1)]);
    }

    public function test_thirty_people_cost_as_many_queries_as_three(): void
    {
        $this->reportsSince('14');
        $count = function (int $number): int {
            $people = [];
            foreach (range(1, $number) as $one) {
                $people[] = $this->person("f{$number}-{$one}", [Role::Foreman])->id;
            }
            $this->project->members()->attach($people);
            Duties::sync();
            $this->travelTo('2026-12-18 10:00');
            DB::enableQueryLog();
            DB::flushQueryLog();
            $scores = Score::of($people, '2026-12-01', '2026-12-18');
            DB::disableQueryLog();
            $this->assertSame([$number, $people], [count($scores), array_keys($scores)]);

            return count(DB::getQueryLog());
        };
        $this->assertSame([4, 4], [$count(3), $count(30)]);
    }
}
