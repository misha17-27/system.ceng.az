<?php

namespace Tests\Feature;

use App\Models\DailyReport;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Support\Control\Duties;
use App\Support\Control\Mark;
use App\Support\Control\Score;
use App\Support\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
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
        $this->reportsSince('14');
        [$sent, $late, $returned] = [$this->sendReport('14', '14 18:00'), $this->sendReport('15', '17 18:00'), $this->sendReport('16', '17 19:00')];
        $draft = $this->report(more: ['work_date' => '2026-12-17']);
        $this->sendBack($returned);
        $this->travelTo('2026-12-18 09:00');
        $this->send($returned);

        $update = require database_path('migrations/2026_12_28_000001_add_first_sent_at_to_daily_reports.php');
        $update->down();
        $this->assertFalse(Schema::hasColumn('daily_reports', 'first_sent_at'));
        $update->up();
        $this->assertSame([[null, null], ['2026-12-14 18:00', '2026-12-14 18:00'], ['2026-12-17 18:00', '2026-12-17 18:00'], ['2026-12-18 09:00', '2026-12-18 09:00']], array_map($this->sendings(...), [$draft, $sent, $late, $returned]));
        $this->assertSame(['17.12' => '0 göndərilməyib', '16.12' => '½ geri qaytarılıb', '15.12' => '½ 1 gün gec göndərilib', '14.12' => '1'], $this->days($this->score('19')));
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
        // Now another report can be written about the 16th. For its mark the one that came first still counts.
        $this->sendReport('16', '19 18:00');
        $this->assertSame(['17.12' => '1', '16.12' => '1'], $this->days($this->score('19', to: '17')));
    }

    /** The manager has corrected two volumes in the report of the foreman, one after the other, and then it turns out that the day was wrong too. */
    public function test_a_report_stays_that_of_its_author_however_often_it_is_corrected(): void
    {
        $this->reportsSince('14');
        $report = $this->sendReport('16', '16 18:00');
        foreach ([null, null, '14'] as $day) {
            $this->assertSame(['16.12' => '1', '15.12' => '0 göndərilməyib', '14.12' => '0 göndərilməyib'], $this->days($this->score('17')));
            $this->approve($report, 'director')->assertSessionHasNoErrors();
            $report = $this->correct($report, 'manager', $day);
        }
        $this->assertSame(['16.12' => '1', '15.12' => '0 göndərilməyib'], $this->days($this->score('17')));
        // Of that day alone there is nothing to say, and nothing for the manager, who has only corrected it.
        $this->assertSame([[], []], [$this->score('17', from: '14', to: '14')->marks, $this->score('17', 'manager')->marks]);
    }

    /** The day was corrected wrongly, and then once more. So nothing has ever come about the 14th. */
    public function test_a_day_on_which_a_report_stood_only_by_mistake_is_missing_again(): void
    {
        $this->reportsSince('14');
        $missing = fn () => array_keys($this->days($this->score('17')), '0 göndərilməyib');
        $this->approve($report = $this->sendReport('16', '16 18:00'))->assertSessionHasNoErrors();
        $this->assertSame(['15.12', '14.12'], $missing());
        $this->approve($wrong = $this->correct($report, 'manager', '14'), 'director')->assertSessionHasNoErrors();
        $this->assertSame(['15.12'], $missing());
        // Until the new correction is approved the former one stands, and either of them may be right.
        $right = $this->correct($wrong, 'manager', '15');
        $this->assertSame([], $missing());
        $this->approve($right, 'director')->assertSessionHasNoErrors();
        $this->assertSame(['14.12'], $missing());
    }

    /** In time every day from the 15th to the 21st. Then comes the morning of the 23rd, and nothing has come about the 22nd yet. */
    private function sendReportsUntilThe21st(): void
    {
        $this->reportsSince('15');
        foreach (['15', '16', '17', '18', '19', '21'] as $day) {
            $this->sendReport($day, "{$day} 18:00");
        }
        $this->travelTo('2026-12-23 08:00');
    }

    /** The director saves the card of the foreman with something else in it. */
    private function saveCard(array $more): void
    {
        $foreman = $this->people['foreman'];
        $card = ['full_name' => $foreman->full_name, 'username' => $foreman->username, 'roles' => ['foreman'], 'is_active' => '1', 'had' => (string) $this->project->id, 'projects' => [$this->project->id], ...$more];
        $this->switchTo('director')->put(route('users.update', $foreman), $card)->assertSessionHasNoErrors()->assertRedirect(route('users'));
    }

    /** @return array<string, array{?array<string, mixed>}> what the director changes on the card of the foreman; null: the project is closed */
    public static function endings(): array
    {
        return ['the project is closed' => [null], 'out of the team' => [['projects' => []]], 'another role' => [['roles' => ['storekeeper']]], 'switched off' => [['is_active' => '0']]];
    }

    /** The report about the 22nd may come until the 23rd is over, but on that morning somebody makes it impossible. */
    #[DataProvider('endings')]
    public function test_a_report_that_could_not_come_until_its_last_day_was_over_is_not_missing(?array $card): void
    {
        $this->sendReportsUntilThe21st();
        $card === null ? $this->closeProject()->assertSessionHas('success', 'Layihə bağlandı.') : $this->saveCard($card);
        $this->travelTo('2026-12-23 12:00');
        $form = ['site_id' => $this->project->sites()->where('code', 'B01')->value('id'), 'work_date' => '2026-12-22', 'weather' => 'clear', 'workers' => '12', 'idle_reason' => 'Yağış yağıb', 'form_key' => $this->key()];
        $this->switchTo($this->people['foreman']->fresh())->post(route('reports.create', $this->project->id), $form);
        $this->assertFalse(DailyReport::where('form_key', $form['form_key'])->exists(), 'the report is still taken');
        $score = $this->score('24');
        $this->assertSame([100, '6 / 6'], [$score->points(), $score->reported()]);
        // Of that day alone nothing is waited for any more.
        $this->assertSame('gözlənilmir', $this->score('24', from: '22')->reported());
    }

    /** One report a day is enough, in whatever project. The former one is out of reach, but what was yesterday can be written in the new one. */
    public function test_whoever_goes_to_another_project_can_still_report_about_yesterday(): void
    {
        $this->sendReportsUntilThe21st();
        $bridge = $this->makeProject('Körpü');
        $bridge->sites()->create(['code' => 'B01', 'name' => 'Bina 1']);
        $this->saveCard(['projects' => [$bridge->id]]);
        $this->switchTo('foreman')->get(route('reports.create', $this->project->id))->assertNotFound();
        $score = $this->score('24', to: '22');
        $this->assertSame([86, '6 / 7'], [$score->points(), $score->reported()]);
        $this->project = $bridge;
        $this->sendReport('22', '23 18:00');
        $score = $this->score('24', to: '22');
        $this->assertSame([100, '7 / 7'], [$score->points(), $score->reported()]);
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
        // Not the 14th, when nothing was expected yet, not Sunday, and not the 22nd, when the building had been handed over. That morning the report about the 21st was not waited for any more either.
        $this->assertSame(['19.12' => '0 göndərilməyib', '18.12' => '0 göndərilməyib', '17.12' => '0 göndərilməyib', '16.12' => '1'], $this->days($this->score('24')));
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
        $said = fn (Score $score) => [$score->points(), collect($score->marks)->countBy('why')->all()];
        $this->assertSame([83, ['' => 5, 'görülməyib' => 1]], $said($this->score('07')));
        $this->closeProject()->assertSessionHas('success');
        $this->assertSame([100, ['' => 5]], $said($this->score('07')));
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

    public function test_more_people_and_projects_do_not_ask_the_database_more_often(): void
    {
        $this->reportsSince('14');
        $report = $this->sendReport('14', '14 18:00');
        [$task, $work] = [$this->task(more: ['due_on' => '2026-12-15']), $this->preparation(more: ['planned_on' => '2026-12-15'])];
        $this->travelTo('2026-12-18 10:00');
        $foreman = $this->people['foreman'];
        $count = function (string $who, string $url): int {
            // What a new day brings up to date is asked about only once, with the first page.
            $this->switchTo($this->people[$who]->fresh())->withSession(array_fill_keys(['reminded_on', 'tenders_on', 'warned_on', 'reports_on'], '2026-12-18'));
            DB::enableQueryLog();
            DB::flushQueryLog();
            $this->get($url)->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $asked = fn () => [$count('director', route('control')), $count('manager', route('control')), $count('manager', route('control.show', $foreman->id)), $count('foreman', route('tasks.score'))];
        $few = $asked();
        foreach (range(1, 10) as $number) {
            $project = $this->makeProject("Obyekt {$number}");
            $more = array_map(fn (int $one) => $this->person("usta{$number}{$one}", [Role::Foreman]), [1, 2, 3]);
            $project->members()->attach([$this->people['manager']->id, $foreman->id, ...array_column($more, 'id')]);
            $new = ['project_id' => $project->id, 'site_id' => $project->sites()->value('id')];
            foreach ([$foreman, ...$more] as $person) {
                $report->replicate()->forceFill([...$new, 'user_id' => $person->id, 'form_key' => $this->key()])->save();
                $task->replicate()->forceFill([...$new, 'assignee_id' => $person->id, 'form_key' => $this->key()])->save();
                $work->replicate()->forceFill(['project_id' => $project->id, 'responsible_id' => $person->id, 'form_key' => $this->key()])->save();
            }
        }
        // Since the same day as the first foreman.
        $this->travelTo('2026-12-14 07:00');
        Duties::sync();
        $this->travelTo('2026-12-18 10:00');
        $this->assertSame($few, $asked());
        $this->assertSame([['20', '1 / 3', '0', '2', '0'], ['4', '1 / 3', '0', '22', '0']], [$this->row('manager', 'Usta103'), $this->row('director', 'Foreman')]);
        DB::enableQueryLog();
        DB::flushQueryLog();
        Score::of(User::pluck('id')->all(), '2026-12-01', '2026-12-31');
        // The people themselves, and then the days off, who had to report, the reports, their corrections, the tasks and the preparations.
        $this->assertCount(1 + 6, DB::getQueryLog());
        DB::disableQueryLog();
    }

    /** Everything was to be done by the 4th. @param array<string, ?string> $tasks title => the day on which it was done */
    private function giveForeman(Project $project, array $tasks): void
    {
        foreach ($tasks as $title => $day) {
            $this->travelTo('2026-12-01 08:00');
            $form = ['title' => $title, 'assignee_id' => $this->people['foreman']->id, 'due_on' => '2026-12-04', 'site_id' => $project->sites()->value('id'), 'form_key' => $this->key()];
            $this->switchTo('director')->post(route('tasks.create', $project->id), $form)->assertSessionHasNoErrors();
            if ($day) {
                $this->travelTo("2026-12-{$day} 18:00");
                $this->switchTo('foreman')->post(route('tasks.move', Task::where('title', $title)->value('id')), ['action' => 'done'])->assertSessionHasNoErrors();
            }
        }
    }

    /** @return list<string> what the table of all people says about one of them: the score first */
    private function row(string $viewer, string $name): array
    {
        preg_match_all('/<tr><td class="what">.*?<\/tr>/s', $this->switchTo($viewer)->get(route('control'))->assertOk()->getContent(), $rows);
        preg_match_all('/<td class="n".*?<\/td>/s', collect($rows[0])->sole(fn (string $row) => str_contains($row, ">{$name}</a>")), $cells);

        return array_map($this->said(...), $cells[0]);
    }

    /** The foreman works in a second project, too, and the manager does not see that one. */
    public function test_everybody_sees_the_same_score_and_of_foreign_projects_only_a_number(): void
    {
        $bridge = $this->makeProject('Gizli körpü');
        $bridge->members()->attach($this->people['foreman']);
        $this->giveForeman($this->project, ['Dam' => '04', 'Divar' => '03', 'Döşəmə' => '06']);
        $this->giveForeman($bridge, ['Körpü dayağı' => null, 'Körpü tiri' => null, 'Körpü yolu' => '05', 'Körpü işığı' => '04']);
        $this->travelTo('2026-12-07 10:00');
        [$theirs, $own] = [route('control.show', $this->people['foreman']->id), route('tasks.score')];
        $part = fn (string $who, string $page): string => strstr($this->said($this->switchTo($who)->get($page)->assertOk()), 'Bal ');
        $numbers = 'Bal 57 Hesabat verib gözlənilmir Vaxtında görülən iş 3 Gecikən iş 4 Geri qaytarılan hesabat 0 Vaxtında görülən iş tam, gecikən və ya geri qaytarılan yarım, görülməyən sıfır sayılır. Bal 100-dən hesablanır.';
        $task = fn (string $title, ?Project $project = null, string $why = '') => "{$title} son tarix: 04.12.2026, ".($project ?? $this->project)->title().($why ? " {$why}" : '');
        $whole = "{$numbers} Balı azaldanlar {$task('Döşəmə', why: '2 gün gec görülüb')} {$task('Körpü dayağı', $bridge, 'görülməyib')} {$task('Körpü tiri', $bridge, 'görülməyib')} {$task('Körpü yolu', $bridge, '1 gün gec görülüb')}"
            ." Vaxtında görülənlər {$task('Dam')} {$task('Divar')} {$task('Körpü işığı', $bridge)}";
        $elsewhere = fn (int $count) => "Başqa layihələr: {$count} Bu layihələr sizə açıq deyil, ona görə yalnız hesabat və işlərin sayı göstərilir.";
        $some = "{$numbers} Balı azaldanlar {$task('Döşəmə', why: '2 gün gec görülüb')} {$elsewhere(3)} Vaxtında görülənlər {$task('Dam')} {$task('Divar')} {$elsewhere(1)}";
        $this->assertSame([$whole, $some, $whole], [$part('director', $theirs), $part('manager', $theirs), $part('foreman', $own)]);
        $row = ['57', 'gözlənilmir', '3', '4', '0'];
        $this->assertSame([$row, $row], [$this->row('director', 'Foreman'), $this->row('manager', 'Foreman')]);
        // Not even where nobody looks.
        foreach ([$theirs, route('control')] as $page) {
            $html = $this->switchTo('manager')->get($page)->getContent();
            $this->assertSame([false, false], [mb_stripos($html, 'körpü'), strpos($html, $bridge->code)]);
        }
        // Out of the team, one knows no more about it oneself, and the score stays what it was.
        $bridge->members()->detach($this->people['foreman']);
        $this->assertSame([$whole, $some, $some], [$part('director', $theirs), $part('manager', $theirs), $part('foreman', $own)]);
    }

    public function test_everybody_opens_the_own_score_and_only_who_leads_opens_those_of_others(): void
    {
        $this->people['stranger'] = $this->person('stranger', [Role::Foreman]);
        $this->makeProject('Bağça')->members()->attach($this->people['stranger']);
        $page = fn (string $person) => route('control.show', $this->people[$person]->id);
        // The own score, the page of a colleague, that of somebody from another project, the table.
        $may = ['director' => [200, 200, 200, 200], 'manager' => [200, 200, 404, 200], ...array_fill_keys(['estimator', 'foreman', 'buyer', 'storekeeper', 'finance'], [200, 403, 403, 403]), 'admin' => [403, 403, 403, 403], 'customer' => [403, 403, 403, 403]];
        $this->assertEqualsCanonicalizing(array_column(Role::cases(), 'value'), array_keys($may));
        foreach ($may as $who => $answers) {
            $this->switchTo($who);
            $this->assertSame($answers, array_map(fn (string $url) => $this->get($url)->getStatusCode(), [route('tasks.score'), $page('foreman'), $page('stranger'), route('control')]), $who);
            // Not even one's own page is opened by the address of the others.
            $this->assertSame(in_array($who, ['director', 'manager'], true) ? 200 : 403, $this->get($page($who))->getStatusCode(), $who);
        }
        $this->switchTo('director')->get($page('admin'))->assertNotFound();
        // The way there is a white button, the orange one gives a task.
        foreach (['manager' => 1, 'foreman' => 0] as $who => $gives) {
            $tasks = $this->switchTo($who)->get(route('tasks'))->assertSee('<a class="btn quiet" href="'.route('tasks.score').'">Mənim balım</a>', false)->getContent();
            $this->assertSame($gives, substr_count($tasks, '<a class="btn" '), $who);
        }
        // One who has no project at the moment sees the page all the same, and is not in the table of the manager.
        $this->project->members()->detach($this->people['foreman']);
        $this->switchTo('foreman')->get(route('tasks.score'))->assertOk()->assertSee('<h1>Mənim balım</h1>', false)->assertSeeInOrder(['aria-label="Bölmələr"', 'aria-current="page" >Tapşırıqlar</a>'], false);
        $this->switchTo('manager')->get($page('foreman'))->assertNotFound();
        $this->get(route('control'))->assertDontSee('>Foreman</a>', false)->assertSee('>Buyer</a>', false);
    }

    public function test_only_what_the_person_may_open_is_a_link(): void
    {
        $this->reportsSince('14');
        $report = $this->sendReport('14', '14 18:00');
        [$task, $work] = [$this->task(more: ['due_on' => '2026-12-14']), $this->preparation(more: ['planned_on' => '2026-12-14'])];
        $this->travelTo('2026-12-17 10:00');
        $links = function (string $who, string $url): array {
            preg_match_all('/<a class="row" href="([^"]+)"/', $this->switchTo($who)->get($url)->assertOk()->assertSee('Gündəlik hesabat, B01')->assertSee('göndərilməyib')->getContent(), $found);
            array_map(fn (string $page) => $this->get($page)->assertOk(), $found[1]);

            return $found[1];
        };
        $all = [route('tasks.show', $task->id), route('preparations.show', $work->id), route('reports.show', $report->id)];
        $this->assertSame([$all, $all], [$links('foreman', route('tasks.score')), $links('manager', route('control.show', $this->people['foreman']->id))]);
        // As a storekeeper the same person does not open reports any more.
        $this->people['foreman']->setRoles([Role::Storekeeper->value]);
        $this->assertSame(array_slice($all, 0, 2), $links('foreman', route('tasks.score')));
    }

    public function test_the_page_says_how_much_is_missing_and_when_nothing_is_counted_yet(): void
    {
        $this->reportsSince('22');
        // In the first days of a month nothing has come and nothing is missing, but a report is expected all the same.
        $this->travelTo('2026-12-23 10:00');
        $this->assertSame([['məlumat azdır', 'hələ sayılmır', '0', '0', '0'], ['məlumat azdır', 'gözlənilmir', '0', '0', '0']], [$this->row('manager', 'Foreman'), $this->row('manager', 'Buyer')]);
        // Before the 22nd nobody waited for one.
        $this->assertSame(['gözlənilmir', 'hələ sayılmır'], [$this->score('23', to: '21')->reported(), $this->score('23', to: '22')->reported()]);
        $none = 'Məlumat azdır: bal üçün ən azı 5 hesabat və ya iş lazımdır, indi 0 var. Hesabat verib hələ sayılmır Vaxtında görülən iş 0 Gecikən iş 0 Geri qaytarılan hesabat 0 Vaxtında görülən iş tam,';
        $page = $this->said($this->switchTo('foreman')->get(route('tasks.score'))->assertOk());
        $this->assertStringContainsString($none, $page);
        $this->assertStringEndsWith('Balı azaldanlar Balı azaldan iş yoxdur. Vaxtında görülənlər Bu dövrdə yoxdur.', $page);
        $this->travelTo('2026-12-26 10:00');
        $this->switchTo('foreman')->get(route('tasks.score'))->assertSee('Məlumat azdır: bal üçün ən azı 5 hesabat və ya iş lazımdır, indi 3 var.')->assertSee('0 / 3');
        $this->assertSame(['məlumat azdır', '0 / 3', '0', '0', '0'], $this->row('manager', 'Foreman'));
        $this->get(route('control'))->assertSee('Hesabat hər iş günü gözlənilir: bazar ertəsindən şənbəyə qədər, bayram, məzuniyyət və xəstəlik günlərindən başqa. Onu növbəti iş gününün sonuna qədər göndərmək olar, ona görə son iş gününün göndərilməmiş hesabatı hələ sayılmır.');
    }

    /** Each list has pages of its own, and leafing in one keeps the page of the other and the days that were chosen. */
    public function test_long_lists_come_page_by_page(): void
    {
        $this->giveForeman($this->project, ['Dam' => '04']);
        $first = Task::sole();
        $this->travelTo('2026-12-23 10:00');
        foreach (range(1, 60) as $days) {
            foreach (['Tez' => today()->subDays($days), 'Gec' => today()] as $title => $done) {
                $first->replicate()->forceFill(['title' => "{$title} {$days}", 'due_on' => today()->subDays($days), 'done_at' => $done, 'form_key' => $this->key()])->save();
            }
        }
        $first->delete();
        $period = ['bas' => '2026-10-01', 'son' => '2026-12-23'];
        $shown = function (array $pages) use ($period): array {
            $page = $this->switchTo('foreman')->get(route('tasks.score', [...$period, ...$pages]))->assertOk()->assertSee('<dt>Bal</dt><dd>75</dd>', false)->getContent();

            return array_map(function (string $title) use ($page): array {
                preg_match_all("/<strong>{$title} (\d+)<\/strong>/", $page, $found);

                return [reset($found[1]), end($found[1]), count($found[1])];
            }, ['Gec', 'Tez']);
        };
        $this->assertSame([['1', '50', 50], ['1', '50', 50]], $shown([]));
        $this->assertSame([['51', '60', 10], ['1', '50', 50]], $shown(['azaldan' => 2]));
        $this->assertSame([['51', '60', 10], ['51', '60', 10]], $shown(['azaldan' => 2, 'vaxtinda' => 2]));
        $this->get(route('tasks.score', [...$period, 'vaxtinda' => 2]))->assertSee(route('tasks.score', [...$period, 'vaxtinda' => 2, 'azaldan' => 2]).'#azaldan')->assertSee(route('tasks.score', [...$period, 'vaxtinda' => 1]).'#vaxtinda');
        // What is only counted stands below the last of them.
        Task::where('title', 'Gec 1')->update(['project_id' => $this->makeProject('Körpü')->id]);
        $this->get(route('tasks.score', $period))->assertSee('Gec 2')->assertDontSee('Başqa layihələr');
        $this->get(route('tasks.score', [...$period, 'azaldan' => 2]))->assertSeeInOrder(['Gec 60', 'Başqa layihələr: 1', 'Vaxtında görülənlər']);
    }
}
