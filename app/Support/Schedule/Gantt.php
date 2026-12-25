<?php

namespace App\Support\Schedule;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/** The works as bars on one line of time that is the same for all of them. Places on it are given in percent of its width. */
class Gantt
{
    /** How many months have their name above the chart: it has to be read on a phone too. */
    private const NAMED = 6;

    private readonly Carbon $from;

    /** How many days the line is long. */
    private readonly int $days;

    public function __construct(Schedule $schedule)
    {
        [$days, $ends] = [[today()->format('Y-m-d')], Workdays::number(today())];
        foreach ($schedule->works as $work) {
            array_push($days, ...array_map($work->task->day(...), ['starts_on', 'ends_on', 'first_starts_on', 'first_ends_on']));
            $ends = max($ends, $work->ends);
        }
        [$first, $last] = [min($days), max(max($days), Workdays::day($ends)->format('Y-m-d'))];
        // A work may have begun before the first day of any plan. No report is about a day that has not come.
        foreach ($schedule->works as $work) {
            if ($work->progress->isReportedBefore($first)) {
                $first = min($first, $work->begunOn() ?? $first);
            }
        }
        $this->from = Carbon::parse($first)->startOfMonth();
        $this->days = Workdays::daysBetween($this->from, Carbon::parse($last)->endOfMonth()) + 1;
    }

    /** From the beginning of one day to the end of the other. */
    public function bar(CarbonInterface|string $from, CarbonInterface|string $to): string
    {
        [$from, $to] = [$this->since($from), $this->since($to) + 1];

        return "left:{$this->part($from)}%;width:{$this->part($to - $from)}%";
    }

    public function at(CarbonInterface|string $day): string
    {
        return "left:{$this->part($this->since($day))}%";
    }

    /** @return list<object{day: Carbon, name: ?string}> the beginning of every month, some of them with their names */
    public function months(): array
    {
        $months = [];
        for ($day = $this->from->copy(); $this->since($day) < $this->days; $day->addMonth()) {
            $months[] = $day->copy();
        }
        $step = max(1, (int) ceil(count($months) / self::NAMED));

        return array_map(fn (Carbon $day, int $index) => (object) ['day' => $day, 'name' => $index % $step === 0 ? $day->format('m.Y') : null], $months, array_keys($months));
    }

    private function since(CarbonInterface|string $day): int
    {
        return Workdays::daysBetween($this->from, $day);
    }

    private function part(int $days): string
    {
        return number_format($days * 100 / $this->days, 3, '.', '');
    }
}
