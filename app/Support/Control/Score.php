<?php

namespace App\Support\Control;

use App\Support\Schedule\Workdays;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Does a person do in time what has a last day? Nothing of it is kept: it is counted anew every time, for all people of a page at once.
 * It covers all projects of a person and does not depend on who asks. What of it the asking person may read is for the page to decide.
 */
readonly class Score
{
    /** With fewer marks than these nothing can be said about a person yet. */
    public const LEAST = 5;

    private const RETURNED = 'geri qaytarılıb';

    /** Whose it is, by which day it had to be done, and when it was. */
    private const WORKS = ['task' => ['tasks', 'assignee_id', 'due_on', 'done_at'], 'preparation' => ['preparations', 'responsible_id', 'planned_on', 'done_on']];

    /**
     * @param  list<Mark>  $marks  the newest first
     * @param  bool  $isAwaited  whether some report of the period may still come in time
     */
    public function __construct(public array $marks = [], public bool $isAwaited = false) {}

    /** From 0 to 100. Null when there are too few marks. */
    public function points(): ?int
    {
        $count = count($this->marks);

        // In whole numbers, so that a half always goes up.
        return $count < self::LEAST ? null : intdiv(100 * array_sum(array_column($this->marks, 'halves')) + $count, 2 * $count);
    }

    /** @return array{days: int, sent: int, inTime: int, late: int, returned: int} for how many days a report counts and has come, and how the works came out */
    public function numbers(): array
    {
        $numbers = ['days' => 0, 'sent' => 0, 'inTime' => 0, 'late' => 0, 'returned' => 0];
        foreach ($this->marks as $mark) {
            if ($mark->kind === 'report') {
                $numbers['days']++;
                $numbers['sent'] += $mark->id ? 1 : 0;
                $numbers['returned'] += $mark->why === self::RETURNED ? 1 : 0;
            } else {
                $numbers[$mark->halves === 2 ? 'inTime' : 'late']++;
            }
        }

        return $numbers;
    }

    /** "4 / 7", or in words why there is nothing to count. */
    public function reported(): string
    {
        ['days' => $days, 'sent' => $sent] = $this->numbers();

        return $days ? "{$sent} / {$days}" : ($this->isAwaited ? 'hələ sayılmır' : 'gözlənilmir');
    }

    /**
     * @param  list<int>  $people
     * @return array<int, self> by person, for each of them
     */
    public static function of(array $people, string $from, string $to): array
    {
        // Until the day on which the last report of the period may still come: somebody who was away after it has longer than the others.
        $off = Duties::off($from);
        $last = max([$to, ...array_map(fn (int $person) => Duties::until($to, $person, $off), $people)]);
        $duties = array_intersect_key(Duties::days($from, $last, $off), array_flip($people));
        [$marks, $awaited] = [array_fill_keys($people, []), []];
        foreach ([self::reports($duties, $off, $from, $to), self::works('task', $people, $from, $to), self::works('preparation', $people, $from, $to)] as $found) {
            foreach ($found as $person => $mark) {
                if ($mark) {
                    $marks[$person][] = $mark;
                } else {
                    $awaited[$person] = true;
                }
            }
        }
        $scores = [];
        foreach ($marks as $person => $some) {
            usort($some, fn (Mark $one, Mark $other) => $other->day <=> $one->day);
            $scores[$person] = new self($some, isset($awaited[$person]));
        }

        return $scores;
    }

    /**
     * One mark for a person and a day, or null as long as a report about that day may still come in time.
     *
     * @param  array<int, array<string, true>>  $duties  by person the days on which there was something to report, see Duties::days()
     * @param  array<int, array<int, true>>  $off  see Duties::off()
     * @return iterable<int, ?Mark> by person
     */
    private static function reports(array $duties, array $off, string $from, string $to): iterable
    {
        [$sent, $moved] = [self::sent(array_keys($duties), $from, $to), self::moved($from, $to)];
        [$today, $until] = [today()->format('Y-m-d'), []];
        foreach ($duties as $person => $days) {
            // Whoever was never away has the same last days as everybody else.
            $whose = isset($off[$person]) ? $person : 0;
            foreach (array_keys($days) as $day) {
                if ($day > $to) {
                    continue;
                }
                $last = $until[$whose][$day] ??= Duties::until($day, $whose, $off);
                if (isset($sent[$person][$day])) {
                    yield $person => self::worst($sent[$person][$day], $day, $last);
                } elseif ($last >= $today) {
                    yield $person => null;
                } elseif (isset($days[$last]) && ! isset($moved[$person][$day])) {
                    // Whoever had nothing to report any more by then is not to blame: the project was closed or they had left it, and the report was not taken.
                    yield $person => new Mark('report', null, $day, 0, 'göndərilməyib', 'Gündəlik hesabat', null);
                }
            }
        }
    }

    /**
     * Of every building the report that was sent first. A correction is not another report.
     *
     * @param  list<int>  $people
     * @return array<int, array<string, array<int, object>>> by person, day and building
     */
    private static function sent(array $people, string $from, string $to): array
    {
        $rows = DB::table('daily_reports')->join('sites', 'sites.id', '=', 'daily_reports.site_id')->whereIntegerInRaw('daily_reports.user_id', $people)->whereNull('daily_reports.corrects_id')->whereNotNull('daily_reports.first_sent_at')
            ->where('daily_reports.work_date', '>=', $from)->where('daily_reports.work_date', '<', day_after($to))->orderBy('daily_reports.first_sent_at')->orderBy('daily_reports.id')
            ->get(['daily_reports.id', 'daily_reports.project_id', 'daily_reports.site_id', 'sites.code', 'daily_reports.user_id', 'daily_reports.work_date', 'daily_reports.return_reason', 'daily_reports.first_sent_at']);
        $sent = [];
        foreach ($rows as $row) {
            $sent[$row->user_id][substr($row->work_date, 0, 10)][$row->site_id] ??= $row;
        }

        return $sent;
    }

    /**
     * The days to which a correction has moved a report. Its author has reported about that day, only under a wrong date, and must not be blamed for it, whoever has corrected it and however often.
     * What was sent back has moved nothing so far, and once a correction has been replaced itself nothing stands on its day any more.
     *
     * @return array<int, array<string, true>> by the author of the first report and by day
     */
    private static function moved(string $from, string $to): array
    {
        $rows = DB::query()->fromRaw("(with recursive chain (work_date, user_id, corrects_id) as (
            select work_date, user_id, corrects_id from daily_reports where corrects_id is not null and status in ('sent', 'approved') and work_date >= ? and work_date < ?
                and not exists (select 1 from daily_reports as newer where newer.corrects_id = daily_reports.id and newer.status = 'approved')
            union all select chain.work_date, daily_reports.user_id, daily_reports.corrects_id from chain join daily_reports on daily_reports.id = chain.corrects_id
        ) select work_date, user_id from chain where corrects_id is null) as moved", [$from, day_after($to)])->get();
        $moved = [];
        foreach ($rows as $row) {
            $moved[$row->user_id][substr($row->work_date, 0, 10)] = true;
        }

        return $moved;
    }

    /** Of several buildings the one with the worst report says how the day was: sent back, or else the latest. @param array<int, object> $reports */
    private static function worst(array $reports, string $day, string $until): Mark
    {
        $late = -1;
        foreach ($reports as $report) {
            $days = $report->return_reason === null ? max(0, Workdays::daysBetween($until, $report->first_sent_at)) : PHP_INT_MAX;
            if ($days > $late) {
                [$worst, $late] = [$report, $days];
            }
        }
        $why = match ($late) {
            0 => '', PHP_INT_MAX => self::RETURNED, default => "{$late} gün gec göndərilib"
        };

        return new Mark('report', $worst->id, $day, $why === '' ? 2 : 1, $why, "Gündəlik hesabat, {$worst->code}", $worst->project_id);
    }

    /**
     * What these people had to do by a day of the period. What was cancelled or is not needed any more counts for nobody.
     *
     * @param  list<int>  $people
     * @return iterable<int, Mark> by person
     */
    private static function works(string $kind, array $people, string $from, string $to): iterable
    {
        [$table, $person, $last, $done] = self::WORKS[$kind];
        $rows = DB::table($table)->join('projects', 'projects.id', '=', "{$table}.project_id")->whereIntegerInRaw("{$table}.{$person}", $people)
            ->where("{$table}.{$last}", '>=', $from)->where("{$table}.{$last}", '<', day_after($to))
            // What was still open when its project closed is nobody's fault.
            ->where(fn (Builder $query) => $query->where("{$table}.status", 'done')->orWhere(fn (Builder $query) => $query->whereIn("{$table}.status", ['new', 'working'])->where("{$table}.{$last}", '<', today()->format('Y-m-d'))->where('projects.status', '!=', 'closed')))
            ->orderBy("{$table}.id")->get(["{$table}.id", "{$table}.project_id", "{$table}.title", "{$table}.status", "{$table}.{$person} as person_id", "{$table}.{$last} as last_day", "{$table}.{$done} as done_day"]);
        foreach ($rows as $row) {
            $late = $row->status === 'done' ? max(0, Workdays::daysBetween($row->last_day, $row->done_day)) : null;
            [$halves, $why] = match ($late) {
                null => [0, 'görülməyib'], 0 => [2, ''], default => [1, "{$late} gün gec görülüb"]
            };
            yield $row->person_id => new Mark($kind, $row->id, substr($row->last_day, 0, 10), $halves, $why, $row->title, $row->project_id);
        }
    }
}
