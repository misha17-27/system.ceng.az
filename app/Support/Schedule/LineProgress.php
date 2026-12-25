<?php

namespace App\Support\Schedule;

use App\Models\Project;
use App\Support\Report\Progress;
use Brick\Math\BigDecimal;
use Brick\Math\BigRational;
use Illuminate\Support\Facades\DB;

/**
 * What the reports say about one line of the estimate, and which of its works has done it. A report knows the line and not the work. So what is done on a day covers first
 * what each work should have by that day, and the rest fills them up, both times in the order of the plan. What a work has got stays with it: neither the next days nor another plan takes it away.
 */
class LineProgress
{
    /** What belongs to no work: it was done before there was a plan, or by a work that has left the schedule. */
    public const OUTSIDE = 0;

    /** The first working day of which nothing is reported yet: what is left goes on from there. */
    public readonly int $goesOn;

    /** @var array<string, BigDecimal> everything done by day. Approved or not: a report that waits for the manager is about work that is done */
    private readonly array $reported;

    /** Of the approved volumes. */
    private readonly BigDecimal $outside;

    /** @var ?array<int, array{?string, ?string}> by work, see days() */
    private ?array $dates = null;

    /**
     * @param  array<int, PlannedWork>  $works  the plan in force by work, in the order of its days
     * @param  array<string, BigDecimal>  $days  approved volumes, the first day first
     * @param  array<string, BigDecimal>  $sent  those that wait for the manager
     * @param  array<int, BigDecimal>  $settled  what each work had when the plan was approved last, and what belonged to none of them
     * @param  array<int, BigDecimal>  $known  the part of it that was approved then
     * @param  string  $until  the day of that approval
     * @param  int  $today  the first working day that is not over
     */
    private function __construct(private readonly array $works, private readonly array $days, array $sent, private readonly array $settled, private readonly array $known, private readonly string $until, int $today)
    {
        $reported = $days;
        foreach ($sent as $day => $volume) {
            $reported[$day] = $volume->plus($days[$day] ?? 0);
        }
        ksort($reported);
        $this->reported = $reported;
        $after = fn (array $days) => max($today, $days ? Workdays::number(array_key_last($days)) + 1 : 0);
        // Once the volume of today is approved, today counts as well: otherwise a work would seem to be a day ahead every evening.
        [$now, $this->goesOn] = [$after($days), $after($reported)];
        $done = $this->divide($days);
        $this->outside = $done[self::OUTSIDE];
        $all = $sent ? $this->divide($reported) : $done;
        foreach ($works as $id => $work) {
            [$work->done, $work->waiting] = [$done[$id], $sent ? $all[$id]->minus($done[$id]) : BigDecimal::zero()];
            [$work->now, $work->goesOn, $work->progress] = [$now, $this->goesOn, $this];
        }
        $this->compare($all, $today);
    }

    /** Something of the line was done before that day, whether it belongs to one of the works or not. */
    public function isReportedBefore(string $day): bool
    {
        return $this->days && array_key_first($this->days) < $day;
    }

    /** @return array{?string, ?string} the days of the approved reports that have brought the first and the last of a work. Null while there are none, and while it is not all done */
    public function days(PlannedWork $work): array
    {
        if ($this->dates === null) {
            $this->dates = array_map(fn () => [null, null], $this->works);
            $this->divide($this->days, function (string $day, array $shares) {
                foreach ($this->works as $id => $work) {
                    $this->dates[$id][0] ??= $shares[$id]->isPositive() ? $day : null;
                    $this->dates[$id][1] ??= $shares[$id]->isLessThan($work->quantity) ? null : $day;
                }
            });
        }
        [$first, $last] = $this->dates[$work->task->id];

        return [$work->done->isPositive() ? $first : null, $work->isDone() ? $last : null];
    }

    /**
     * How far every work is behind its plan. Nobody can say on which floor it was done: as long as the line as a whole goes by the plan, none of its works is late.
     * The first report of today does not end the day, another brigade may report as well. So until tomorrow it is what was missing this morning, or less if the plan of today is nearly reached.
     *
     * @param  array<int, BigDecimal>  $all  what everyone has, approved or not
     */
    private function compare(array $all, int $today): void
    {
        $isBefore = fn (string $day) => Workdays::number($day) < $today;
        $ends = $this->goesOn > $today ? [[$today - 1, $this->divide(array_filter($this->reported, $isBefore, ARRAY_FILTER_USE_KEY))], [$today, $all]] : [[$today - 1, $all]];
        foreach ($ends as $index => [$day, $shares]) {
            $lacks = [];
            foreach ($this->works as $id => $work) {
                $lacks[$id] = $work->exactly($day)->minus($shares[$id]);
            }
            $ofLine = count($lacks) > 1 ? BigRational::sum(...array_values($lacks)) : null;
            foreach ($this->works as $id => $work) {
                $missing = $ofLine ? BigRational::min($lacks[$id], $ofLine) : $lacks[$id];
                if ($index === 0 || $missing->isLessThan($work->missing)) {
                    [$work->missing, $work->missingBy] = [$missing, $day];
                }
            }
        }
    }

    /**
     * @param  array<int, array<int, PlannedWork>>  $works  by line and work
     * @param  int  $today  the first working day that is not over
     * @return array<int, self> by line
     */
    public static function of(Project $project, array $works, int $today): array
    {
        if (! $works) {
            return [];
        }
        $ids = array_keys($works);
        [$days, $sent] = [Progress::days($project->id, $ids), Progress::days($project->id, $ids, 'sent')];
        $settled = $known = $until = $lines = [];
        foreach (DB::table('schedule_shares')->whereIntegerInRaw('estimate_line_id', $ids)->get() as $row) {
            [$line, $id] = [$row->estimate_line_id, $row->task_id ?? self::OUTSIDE];
            [$settled[$line][$id], $known[$line][$id], $until[$line]] = [decimal($row->quantity), decimal($row->approved), substr($row->until, 0, 10)];
        }
        foreach ($works as $line => $its) {
            $none = array_fill_keys([self::OUTSIDE, ...array_keys($its)], BigDecimal::zero());
            $lines[$line] = new self($its, $days[$line] ?? [], $sent[$line] ?? [], array_replace($none, array_intersect_key($settled[$line] ?? [], $none)), array_replace($none, array_intersect_key($known[$line] ?? [], $none)), $until[$line] ?? '', $today);
        }

        return $lines;
    }

    /** @param array<int, array<int, BigDecimal>> $settled by line and work, see settle() */
    public static function keep(Schedule $schedule, array $settled): void
    {
        DB::table('schedule_shares')->whereIntegerInRaw('estimate_line_id', array_keys($settled))->delete();
        $rows = [];
        foreach ($settled as $line => $shares) {
            $approved = $schedule->line($line)->approved($shares);
            foreach ($shares as $task => $share) {
                $rows[] = ['project_id' => $schedule->project->id, 'estimate_line_id' => $line, 'task_id' => $task === self::OUTSIDE ? null : $task, 'quantity' => (string) $share, 'approved' => (string) $approved[$task], 'until' => today()->format('Y-m-d')];
            }
        }
        foreach (array_chunk($rows, 500) as $some) {
            DB::table('schedule_shares')->insert($some);
        }
    }

    /**
     * Whose these volumes are.
     *
     * @param  array<string, BigDecimal>  $days  the first day first
     * @param  ?callable(string, array<int, BigDecimal>): void  $each  is told what everyone has by the end of each of these days
     * @return array<int, BigDecimal> by work, and what belongs to none of them
     */
    private function divide(array $days, ?callable $each = null): array
    {
        $shares = array_fill_keys([self::OUTSIDE, ...array_keys($this->works)], BigDecimal::zero());
        $old = array_filter($days, fn (string $day) => $day <= $this->until, ARRAY_FILTER_USE_KEY);
        $new = array_diff_key($days, $old);
        $volume = BigDecimal::zero();
        foreach ($old as $day => $more) {
            $volume = $volume->plus($more);
            if ($each) {
                $each($day, self::pour($volume, $this->rounds(Workdays::number($day), isSettled: true)));
            }
        }
        if ($old) {
            $shares = self::pour($volume, $this->rounds(Workdays::number($this->until), isSettled: true));
            $each && $each(array_key_last($old), $shares);
        }
        if ($new && ! $each && count($this->works) < 2) {
            // A single work gets all of it, whatever the day is.
            $new = [array_key_last($new) => self::sum($new)];
        }
        foreach ($new as $day => $more) {
            $shares = self::pour($more, $this->rounds(Workdays::number($day)), $shares);
            $each && $each($day, $shares);
        }

        return $shares;
    }

    /**
     * Up to which volume each of them is filled, round by round.
     *
     * @param  bool  $isSettled  for the days up to the last approval of the plan. What was settled then comes first, and of that what had been approved. If a report has become smaller since, the last ones lose
     * @return list<array<int, BigDecimal>>
     */
    private function rounds(int $day, bool $isSettled = false): array
    {
        $whole = array_map(fn (PlannedWork $work) => $work->quantity, $this->works);
        // A single work gets all of it, whatever the day is.
        $planned = count($this->works) > 1 ? array_map(fn (PlannedWork $work) => $work->plannedBy($day), $this->works) : [];
        if (! $isSettled) {
            return [$planned, $whole];
        }
        $due = [];
        foreach ($planned as $id => $volume) {
            $due[$id] = BigDecimal::min($volume, $this->known[$id]);
        }

        // Nobody's part is first in both of them.
        return [$due, $this->known, $this->settled, $planned, $whole];
    }

    /**
     * @param  list<array<int, BigDecimal>>  $rounds
     * @param  array<int, BigDecimal>  $shares  what they have already
     * @return array<int, BigDecimal>
     */
    private static function pour(BigDecimal $volume, array $rounds, array $shares = []): array
    {
        foreach ($rounds as $round) {
            foreach ($round as $id => $most) {
                $shares[$id] ??= BigDecimal::zero();
                if ($volume->isPositive() && $most->isGreaterThan($shares[$id])) {
                    $more = BigDecimal::min($most->minus($shares[$id]), $volume);
                    [$shares[$id], $volume] = [$shares[$id]->plus($more), $volume->minus($more)];
                }
            }
        }

        return $shares;
    }

    /** @param array<BigDecimal> $volumes */
    private static function sum(array $volumes): BigDecimal
    {
        return array_reduce($volumes, fn (BigDecimal $sum, BigDecimal $volume) => $sum->plus($volume), BigDecimal::zero());
    }

    /** @return array<int, BigDecimal> what each work has, approved or not */
    private function had(): array
    {
        return array_map(fn (PlannedWork $work) => $work->done->plus($work->waiting), $this->works);
    }

    /** What is done and belongs to no work of the schedule. */
    public function loose(): BigDecimal
    {
        return self::sum($this->reported)->minus(self::sum($this->had()));
    }

    /**
     * Whose everything done will be with another plan. What a work has stays with it as far as it fits. The rest goes to a new work if it was done since that work begins,
     * and what never belonged to anybody goes to a work that becomes bigger in the same way. Otherwise it is the part of the line that is not planned, and only what has no room there fills up the works, first the new and the bigger ones.
     *
     * @param  array<int, array{BigDecimal, int, int}>  $plan  the volume, the first and the last day of every work, in the order of the plan
     * @param  BigDecimal  $whole  how much the estimate has
     * @return array<int, BigDecimal> by work, and what belongs to none of them under OUTSIDE
     */
    public function settle(array $plan, BigDecimal $whole): array
    {
        $had = $this->had();
        $shares = [];
        foreach ($plan as $id => [$quantity]) {
            $shares[$id] = BigDecimal::min($had[$id] ?? 0, $quantity);
        }
        [$loose, $gone] = [$this->loose(), self::sum($had)->minus(self::sum($shares))];
        $give = function (int $id, BigDecimal $from, BigDecimal $upTo) use (&$shares): BigDecimal {
            $more = BigDecimal::max(BigDecimal::min($from, $upTo->minus($shares[$id])), 0);
            $shares[$id] = $shares[$id]->plus($more);

            return $from->minus($more);
        };
        $since = fn (int $id) => BigDecimal::min($plan[$id][0], self::sum(array_filter($this->reported, fn (string $day) => Workdays::number($day) >= $plan[$id][1], ARRAY_FILTER_USE_KEY)));
        $new = array_diff_key($plan, $this->works);
        $bigger = array_filter(array_intersect_key($plan, $this->works), fn (array $work, int $id) => $work[0]->isGreaterThan($this->works[$id]->quantity), ARRAY_FILTER_USE_BOTH);
        foreach (array_keys($new) as $id) {
            $loose = $give($id, $loose, $since($id));
            $gone = $give($id, $gone, $since($id));
        }
        foreach (array_keys($bigger) as $id) {
            $loose = $give($id, $loose, $since($id));
        }
        $rest = $gone->plus($loose);
        $outside = BigDecimal::min($rest, BigDecimal::max($whole->minus(self::sum(array_column($plan, 0))), 0));
        $rest = $rest->minus($outside);
        foreach (array_intersect_key($plan, $new + $bigger) + $plan as $id => [$quantity]) {
            $rest = $give($id, $rest, $quantity);
        }

        return array_filter([self::OUTSIDE => $outside] + $shares, fn (BigDecimal $share) => $share->isPositive());
    }

    /** Which part of these shares is approved. What is approved stays with the work that has it. @return array<int, BigDecimal> */
    private function approved(array $shares): array
    {
        $done = [self::OUTSIDE => $this->outside] + array_map(fn (PlannedWork $work) => $work->done, $this->works);
        $kept = [];
        foreach ($shares as $id => $share) {
            $kept[$id] = BigDecimal::min($done[$id] ?? 0, $share);
        }

        return self::pour(self::sum($this->days), [$kept, $shares]);
    }
}
