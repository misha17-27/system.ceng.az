<?php

namespace App\Support;

use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\Project;
use App\Models\ScheduleTask;
use Brick\Math\BigDecimal;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The schedule of a project as it stands today: how every work goes, when it will really end, what waits for it, and what material has to be bought by which day.
 * All of it is counted from the plan in force, the approved reports, the stock and the orders. Nothing of it is stored.
 */
class Schedule
{
    /** @var Collection<int, ScheduleTask> all that is in the plan or waits to be, by id */
    public readonly Collection $tasks;

    /** @var Collection<int, PlannedWork> the plan in force, by id, in the order of its days */
    public readonly Collection $works;

    /** The first working day that is not over. */
    public readonly int $now;

    /** @var array<int, LineProgress> by line of the estimate */
    private array $lines;

    /** @var ?Collection<int, WorkMaterial> */
    private ?Collection $materials = null;

    public function __construct(public readonly Project $project)
    {
        $this->now = Workdays::from(today());
        $this->tasks = ScheduleTask::present()->with(['line.site', 'line.estimate', 'responsible', 'previous:id'])->where('project_id', $project->id)->orderBy('id')->get()->toBase()
            ->each(fn (ScheduleTask $task) => $task->setRelation('project', $project))->keyBy('id');
        $this->works = $this->tasks->filter(fn (ScheduleTask $task) => $task->isInForce())->map(fn (ScheduleTask $task) => new PlannedWork($task, $this->now))
            ->sortBy(fn (PlannedWork $work) => [$work->start, $work->end, $work->task->id]);
        $works = array_fill_keys($this->tasks->pluck('estimate_line_id')->all(), []);
        foreach ($this->works as $id => $work) {
            $works[$work->task->estimate_line_id][$id] = $work;
        }
        $this->lines = LineProgress::of($project, $works, $this->now);
        foreach ($this->works as $work) {
            foreach ($work->task->previous as $before) {
                if ($before = $this->works->get($before->id)) {
                    [$work->previous[$before->task->id], $before->next[$work->task->id]] = [$before, $work];
                }
            }
        }
        foreach (self::inOrder($this->works->all(), fn (PlannedWork $work) => $work->previous) as $work) {
            $work->expect(max([0, ...array_values(array_map(fn (PlannedWork $before) => $before->isOpen() ? $before->ends : 0, $work->previous))]));
        }
    }

    /**
     * What has to end first stands first. Links never go round in a circle, see Planning::link().
     *
     * @template T of object
     *
     * @param  array<int, T>  $all
     * @param  callable(T): array<int, mixed>  $previous  by the same keys
     * @return list<T>
     */
    public static function inOrder(array $all, callable $previous): array
    {
        [$ordered, $seen, $stack] = [[], [], array_reverse(array_keys($all))];
        // Without calls inside calls: a chain of works can be long.
        while ($stack) {
            $id = array_pop($stack);
            if (($seen[$id] ?? 0) === 2) {
                continue;
            }
            $before = ($seen[$id] ?? 0) === 1 ? [] : array_filter(array_keys($previous($all[$id])), fn (int $key) => isset($all[$key]) && ! isset($seen[$key]));
            if ($before) {
                $seen[$id] = 1;
                array_push($stack, $id, ...$before);
            } else {
                $seen[$id] = 2;
                $ordered[] = $all[$id];
            }
        }

        return $ordered;
    }

    /** What is done of a line, whether it is in the schedule or not. */
    public function line(int $id): LineProgress
    {
        return $this->lines[$id] ??= LineProgress::of($this->project, [$id => []], $this->now)[$id];
    }

    /**
     * Whose everything done on some lines will be with another plan, see LineProgress::settle().
     *
     * @param  array<int>  $lines
     * @param  callable(ScheduleTask): ?array{BigDecimal|string, CarbonInterface, CarbonInterface}  $plan  the volume, the first and the last day of a work. Null if it is not in that plan
     * @return array<int, array<int, BigDecimal>> by line and work
     */
    public function settle(array $lines, callable $plan): array
    {
        return $this->tasks->whereIn('estimate_line_id', $lines)->groupBy('estimate_line_id')->map(function (Collection $tasks, int $line) use ($plan) {
            $works = $tasks->mapWithKeys(fn (ScheduleTask $task) => [$task->id => $plan($task)])->filter()
                ->map(fn (array $work) => [BigDecimal::of($work[0]), Workdays::from($work[1]), Workdays::number($work[2])])->sortBy(fn (array $work, int $id) => [$work[1], $work[2], $id]);

            return $this->line($line)->settle($works->all(), $tasks->first()->line->plan());
        })->all();
    }

    /** The same for the plan that waits to be approved. @return array<int, array<int, BigDecimal>> by line and work, only the lines on which something changes */
    public function settled(): array
    {
        return $this->settle($this->changed()->pluck('estimate_line_id')->all(), fn (ScheduleTask $task) => $task->is_leaving ? null : array_map($task->wanted(...), ScheduleTask::PLAN));
    }

    /** @return Collection<int, PlannedWork> */
    private function open(): Collection
    {
        return $this->works->filter(fn (PlannedWork $work) => $work->isOpen());
    }

    /** The last day of the plan in force. */
    public function endsOn(): ?Carbon
    {
        $last = $this->works->reject(fn (PlannedWork $work) => $work->isGone())->max('end');

        return $last ? Workdays::day($last) : null;
    }

    /** When it will really end. Before the last day of the plan nobody is surprised. */
    public function expectedOn(): ?Carbon
    {
        $last = $this->endsOn();

        return $last ? Workdays::day(max(Workdays::number($last), (int) $this->open()->max('ends'))) : null;
    }

    /** How many working days later than planned everything will end. */
    public function delay(): int
    {
        return $this->endsOn() && $this->project->isGoingOn() ? Workdays::number($this->expectedOn()) - Workdays::number($this->endsOn()) : 0;
    }

    /** @return Collection<int, PlannedWork> what should have begun, gone on faster or ended. Once the building is handed over, nothing should. */
    public function late(): Collection
    {
        return $this->works->filter(fn (PlannedWork $work) => $this->project->isGoingOn() && $work->isLate());
    }

    /** @return Collection<int, PlannedWork> those that will not go by the plan, although some of them have not begun */
    public function delayed(): Collection
    {
        return $this->open()->filter(fn (PlannedWork $work) => $work->ends > $work->end || $work->begins > $work->start);
    }

    /** @return Collection<int, ScheduleTask> what waits to be approved */
    public function changed(): Collection
    {
        return $this->tasks->filter(fn (ScheduleTask $task) => $task->isChanged());
    }

    /**
     * How much of each line is given to works as they are wanted.
     *
     * @return array<int, BigDecimal> by line of the estimate
     */
    public function distributed(?ScheduleTask $except = null): array
    {
        return self::distribute($this->tasks, $except);
    }

    /** @param iterable<ScheduleTask> $tasks */
    public static function distribute(iterable $tasks, ?ScheduleTask $except = null): array
    {
        $sums = [];
        foreach ($tasks as $task) {
            if (! $task->is_leaving && $task->id !== $except?->id) {
                $sums[$task->estimate_line_id] = ($sums[$task->estimate_line_id] ?? BigDecimal::zero())->plus($task->wanted('quantity'));
            }
        }

        return $sums;
    }

    /** @return Collection<int, object{line: EstimateLine, planned: BigDecimal}> lines that have more in the schedule than in the estimate: it has become less there */
    public function excess(): Collection
    {
        $lines = $this->tasks->pluck('line')->keyBy('id');

        return collect($this->distributed())->map(fn (BigDecimal $planned, int $id) => (object) ['line' => $lines[$id], 'planned' => $planned])
            ->filter(fn (object $row) => ! $row->line->isRemoved() && $row->planned->isGreaterThan($row->line->plan()));
    }

    /** @return Collection<int, WorkMaterial> what the works that are not finished need on the site, the first to be bought first */
    public function materials(): Collection
    {
        return $this->materials ??= WorkMaterial::of($this);
    }

    /**
     * What nobody has ordered yet.
     *
     * @return array<string, WorkMaterial> by position, each with the need that has to be bought first
     */
    public function toBuy(): array
    {
        $first = [];
        foreach ($this->materials() as $need) {
            foreach ($need->missing->isPositive() ? $need->refs : [] as $ref) {
                $first[$ref] ??= $need;
            }
        }

        return $first;
    }

    /**
     * Everything that waits for this work, directly or through other works, and the work itself.
     *
     * @return array<int, true> by work
     */
    public function dependents(ScheduleTask $task): array
    {
        $next = [];
        foreach ($this->tasks as $other) {
            foreach ($other->previous as $before) {
                $next[$before->id][] = $other->id;
            }
        }
        [$found, $left] = [[$task->id => true], [$task->id]];
        while ($left) {
            foreach ($next[array_pop($left)] ?? [] as $id) {
                if (! isset($found[$id])) {
                    $found[$id] = true;
                    $left[] = $id;
                }
            }
        }

        return $found;
    }

    /** What the person saw. The days that go by change nothing in it. */
    public function mark(): string
    {
        return seen($this->tasks->map(fn (ScheduleTask $task) => $task->getAttributes())->values()->all());
    }
}
