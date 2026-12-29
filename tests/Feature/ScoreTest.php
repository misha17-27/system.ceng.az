<?php

namespace Tests\Feature;

use App\Models\DailyReport;
use App\Support\Control\Duties;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
}
