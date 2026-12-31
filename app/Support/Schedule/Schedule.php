<?php

namespace App\Support\Schedule;

use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\Project;
use App\Models\ScheduleTask;
use App\Models\User;
use App\Support\Drawing\DrawingCheck;
use App\Support\Supply\Supply;
use Brick\Math\BigDecimal;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as Records;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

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

    private readonly bool $isWhole;

    /** @var ?Collection<int, PlannedWork> */
    private ?Collection $late = null;

    /** @var ?Collection<int, WorkMaterial> */
    private ?Collection $materials = null;

    /**
     * @param  ?array<int>  $lines  only the works on these lines of the estimate, see needsIn(). Nothing can be said then about the days on which they will really go
     * @param  ?Collection<int, ScheduleTask>  $tasks  all its works, if a page has read them for several projects together, see Overdue::works()
     */
    public function __construct(public readonly Project $project, ?array $lines = null, ?Collection $tasks = null)
    {
        $this->isWhole = $lines === null;
        $this->now = Workdays::from(today());
        $this->tasks = self::read($project, $lines, $tasks);
        $this->works = $this->tasks->filter(fn (ScheduleTask $task) => $task->isInForce())->map(fn (ScheduleTask $task) => new PlannedWork($task, $this->now))
            // They come in the order of their ids. Neither day has more than five digits.
            ->sortBy(fn (PlannedWork $work) => $work->start * 100000 + $work->end);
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

    /** @return Collection<int, ScheduleTask> by id, each with its line, the person who answers for it and what has to end before it */
    private static function read(Project $project, ?array $lines, ?Collection $tasks): Collection
    {
        $areTogether = $tasks !== null;
        $tasks ??= ScheduleTask::present()->where('project_id', $project->id)->when($lines !== null, fn (Builder $query) => $query->whereIntegerInRaw('estimate_line_id', $lines))->orderBy('id')->get()->toBase();
        if ($tasks->isEmpty()) {
            return $tasks;
        }
        $tasks = $tasks->keyBy('id');
        // The material of these works is in the same buildings and estimates, see WorkMaterial::of(). A page with several projects has read them for all of them together.
        relate($tasks, 'line', 'estimate_line_id', EstimateLine::ofProject($areTogether ? $project->loadMissing(['sites', 'estimates']) : $project->load(['sites', 'estimates']), $tasks->map(fn (ScheduleTask $task) => $task->getAttributes()['estimate_line_id']), isLoaded: true));
        if (! $tasks->first()->relationLoaded('responsible')) {
            relate($tasks, 'responsible', 'responsible_id', User::whereIntegerInRaw('id', $tasks->map(fn (ScheduleTask $task) => $task->getAttributes()['responsible_id'])->filter()->unique())->get());
        }
        $previous = [];
        foreach (DB::table('schedule_links')->whereIn('task_id', ScheduleTask::present()->where('project_id', $project->id)->select('id'))->orderBy('previous_id')->get() as $link) {
            if ($before = $tasks->get($link->previous_id)) {
                $previous[$link->task_id][] = $before;
            }
        }

        return $tasks->each(fn (ScheduleTask $task, int $id) => $task->setRelation('project', $project)->setRelation('previous', new Records($previous[$id] ?? [])));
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

    /** What should be done by now, in sale prices, and no more of a line than the estimate has. Null: no plan is in force, or nothing is expected any more. */
    public function due(): ?BigDecimal
    {
        $works = $this->project->isGoingOn() ? $this->works->reject(fn (PlannedWork $work) => $work->isGone()) : collect();

        return $works->isEmpty() ? null : $works->groupBy(fn (PlannedWork $work) => $work->task->estimate_line_id)->reduce(function (BigDecimal $sum, Collection $parts) {
            $line = $parts->first()->task->line;
            $volume = $parts->reduce(fn (BigDecimal $sum, PlannedWork $work) => $sum->plus($work->planned()), BigDecimal::zero());

            return $sum->plus($line->saleOf(BigDecimal::min($volume, $line->plan())) ?? 0);
        }, BigDecimal::zero()->toScale(2));
    }

    /** The last day of the plan in force. */
    public function endsOn(): ?Carbon
    {
        $last = $this->works->reject(fn (PlannedWork $work) => $work->isGone())->max('end');

        return $last ? Workdays::day($last) : null;
    }

    /** The last day as it will be once everything that waits is approved. */
    public function wantedEnd(): ?Carbon
    {
        return $this->tasks->reject(fn (ScheduleTask $task) => $task->is_leaving || $task->line->isRemoved())->map(fn (ScheduleTask $task) => $task->wanted('ends_on'))->sort()->last();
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
        return $this->late ??= $this->works->filter(fn (PlannedWork $work) => $this->project->isGoingOn() && $work->isLate());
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
                $sums[$task->estimate_line_id] = $task->wantedVolume()->plus($sums[$task->estimate_line_id] ?? 0);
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
     * @return array<string, array<int, WorkMaterial>> by position and building, each with the need that has to be bought first. Under 0 stands the first of all
     */
    public function toBuy(): array
    {
        return self::first($this->materials());
    }

    /** @param Collection<int, WorkMaterial> $needs */
    private static function first(Collection $needs): array
    {
        $first = [];
        foreach ($needs as $need) {
            foreach ($need->missing->isPositive() ? $need->refs : [] as $ref) {
                $first[$ref][0] ??= $need;
                $first[$ref][$need->building()] ??= $need;
            }
        }

        return $first;
    }

    /**
     * The same material may lie under other codes, and then all of them are one heap, see DrawingCheck::wanting().
     *
     * @param  Collection<int, EstimateLine|ExtraMaterial>  $items
     * @return array{list<string>, ?DrawingCheck} all their positions, and what has found that out
     */
    private static function together(Project $project, Collection $items): array
    {
        $check = DrawingCheck::shared($project, $items);

        return [$check ? array_map(strval(...), array_keys($check->wanting($items))) : $items->map(fn (EstimateLine|ExtraMaterial $item) => $item->ref())->unique()->values()->all(), $check];
    }

    /**
     * What materials() says about these, and about nothing but what is counted together with them.
     *
     * @param  Collection<int, EstimateLine|ExtraMaterial>  $items
     * @param  bool  $isShared  see WorkMaterial::of()
     * @return Collection<int, WorkMaterial>
     */
    public function needsOf(Collection $items, bool $isShared = true): Collection
    {
        [$refs, $check] = self::together($this->project, $items);

        return WorkMaterial::of($this, $refs, $check, $isShared);
    }

    /**
     * What the works need of other materials, whether these works have been read here or not.
     *
     * @param  Collection<int, EstimateLine|ExtraMaterial>  $items
     * @return Collection<int, WorkMaterial>
     */
    public function needsBeside(Collection $items): Collection
    {
        return $this->isWhole ? $this->needsOf($items, isShared: false) : self::needsIn($this->project, $items, isShared: false);
    }

    /**
     * The same where nobody asks about anything else in the schedule. Only the works that need these materials are counted then, and that is a small part of it.
     *
     * @param  Collection<int, EstimateLine|ExtraMaterial>  $items
     * @param  bool  $isShared  see WorkMaterial::of()
     * @return Collection<int, WorkMaterial>
     */
    public static function needsIn(Project $project, Collection $items, bool $isShared = true): Collection
    {
        if (! $project->isGoingOn()) {
            return collect();
        }
        [$refs, $check] = self::together($project, $items);
        $lines = Supply::only(DB::table('schedule_materials')->join('schedule_tasks', 'schedule_tasks.id', '=', 'schedule_materials.task_id')->where(aside('project_id'), $project->id)->whereNull('removed_in'), 'schedule_materials', $refs)
            ->distinct()->pluck('schedule_tasks.estimate_line_id')->all();

        return $lines ? WorkMaterial::of(new self($project, $lines), $refs, $check, $isShared) : collect();
    }

    /**
     * Of many projects those where firstNeeds() may find something: mostly nothing has to be asked project by project.
     *
     * @param  list<int>  $projectIds
     * @param  list<string>  $refs  materials of these projects
     * @return list<int>
     */
    public static function speaking(array $projectIds, array $refs): array
    {
        $named = Supply::only(DB::table('schedule_materials')->join('schedule_tasks', 'schedule_tasks.id', '=', 'schedule_materials.task_id')->whereIn(aside('project_id'), $projectIds)->whereNull('removed_in'), 'schedule_materials', $refs);

        return [...$named->distinct()->pluck('project_id')->all(), ...DrawingCheck::sharing($projectIds)];
    }

    /**
     * What toBuy() says about these materials.
     *
     * @param  Collection<int, EstimateLine|ExtraMaterial>  $items
     * @return array<string, array<int, WorkMaterial>> by position and building
     */
    public static function firstNeeds(Project $project, Collection $items): array
    {
        return self::first(self::needsIn($project, $items));
    }

    /**
     * Everything that waits for these works, directly or through other works, and the works themselves.
     *
     * @return array<int, true> by work
     */
    public function dependents(ScheduleTask ...$tasks): array
    {
        $next = [];
        foreach ($this->tasks as $other) {
            foreach ($other->previous as $before) {
                $next[$before->id][] = $other->id;
            }
        }
        $left = array_map(fn (ScheduleTask $task) => $task->id, $tasks);
        $found = array_fill_keys($left, true);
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
