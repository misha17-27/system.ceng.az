<?php

namespace App\Support\Change;

use App\Models\ChangeLine;
use App\Models\ChangeTask;
use App\Models\ScheduleTask;
use App\Support\Schedule\Planning;
use App\Support\Schedule\Schedule;
use App\Support\Schedule\Workdays;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonInterface;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/** What a request does to the works of the schedule, and how many days more the contract needs because of that. It comes into force together with the request, see Planning::enact(). */
class ChangeDays
{
    public readonly Schedule $schedule;

    /** @var Collection<int, ScheduleTask> the works in force by id. What nobody has approved yet is no part of the plan */
    private readonly Collection $tasks;

    /** @var ?array<int, ?array{BigDecimal, int, int}> see byItself() */
    private ?array $byItself = null;

    /** @var ?array<int, ?array{BigDecimal, int, int}> see works() */
    private ?array $works = null;

    /** @var ?array<int, ?array{string, string, string}> see foreseen() */
    private ?array $foreseen = null;

    public function __construct(private readonly ChangeSums $sums)
    {
        $this->schedule = new Schedule($sums->change->project);
        $this->tasks = $this->schedule->tasks->filter(fn (ScheduleTask $task) => $task->isInForce());
    }

    /**
     * By how many working days the last day of a work moves with another volume, if it goes as fast as it was planned.
     *
     * @param  int  $today  the first working day that is not over. What comes on top of a work whose days are over can only be done from then on
     */
    public static function propose(ScheduleTask $task, BigDecimal $volume, int $today): int
    {
        $length = max(1, Workdays::between($task->day('starts_on'), $task->day('ends_on')));
        $more = max(1, $volume->multipliedBy($length)->dividedBy($task->volume('quantity'), 0, RoundingMode::Up)->toInt()) - $length;

        return $more > 0 ? $more + max(0, $today - 1 - Workdays::number($task->day('ends_on'))) : $more;
    }

    /**
     * What stands in the form, as it is kept: "+40 m², the last day 4 working days later". So another request about the same work may come into force first.
     *
     * @param  BigDecimal  $volume  the whole of it. Nothing: the work leaves the schedule
     * @return array{quantity: ?string, starts: int, ends: int} see ChangeTask
     */
    public static function difference(ScheduleTask $task, BigDecimal $volume, CarbonInterface|string $startsOn, CarbonInterface|string $endsOn): array
    {
        return $volume->isZero() ? ['quantity' => null, 'starts' => 0, 'ends' => 0] : [
            'quantity' => (string) $volume->minus($task->volume('quantity')),
            'starts' => Workdays::from($startsOn) - Workdays::from($task->day('starts_on')), 'ends' => Workdays::number($endsOn) - Workdays::number($task->day('ends_on')),
        ];
    }

    /** @return Collection<int, ScheduleTask> the works in force on the lines whose volume changes, and those that somebody has written something about */
    public function own(): Collection
    {
        [$volumes, $written] = [$this->sums->volumes(), $this->sums->change->tasks->pluck('task_id')->flip()];

        return $this->tasks->filter(fn (ScheduleTask $task) => isset($written[$task->id]) || isset($volumes[$task->estimate_line_id]) && ! $volumes[$task->estimate_line_id]->isZero());
    }

    /** @return array<int, int> the lines that are taken out, by their number. Whatever was written about their works, these go with them */
    private function gone(): array
    {
        return $this->sums->rows->where('what', 'remove')->pluck('estimate_line_id', 'estimate_line_id')->all();
    }

    /** Whether the line of this work has left the estimate and does not come back with the request: then its days say nothing any more. */
    private function isOver(ScheduleTask $task): bool
    {
        return $task->line->isRemoved() && ! $this->sums->rows->contains(fn (ChangeLine $row) => $row->isNew() && $row->estimate_line_id === $task->estimate_line_id);
    }

    /**
     * What follows for the works if nobody writes anything about them. The only work of a line takes its new volume at its own speed, and with a line that is taken out its works go. Between several works of one line only a person can divide it.
     *
     * @return array<int, ?array{BigDecimal, int, int}> see works()
     */
    public function byItself(): array
    {
        if ($this->byItself !== null) {
            return $this->byItself;
        }
        [$gone, $volumes, $this->byItself] = [$this->gone(), $this->sums->volumes(), []];
        foreach ($this->own()->groupBy('estimate_line_id') as $line => $tasks) {
            foreach ($tasks as $task) {
                if (isset($gone[$line])) {
                    $this->byItself[$task->id] = null;
                } elseif ($tasks->count() === 1 && isset($volumes[$line])) {
                    [$now, $plan] = [$task->volume('quantity'), $task->line->plan()];
                    $new = $plan->plus($volumes[$line]);
                    // It may be only a part of the line, and then the rest is not planned yet.
                    $volume = $now->isEqualTo($plan) ? $new : BigDecimal::min($now, $new);
                    if ($volume->isPositive() && ! $volume->isEqualTo($now)) {
                        // What the reports have on top of the plan is done, and takes no day any more. Most requests are about just that.
                        $left = BigDecimal::max(BigDecimal::min($now, $volume), $volume->minus($this->schedule->line($line)->loose()));
                        $this->byItself[$task->id] = [$volume->minus($now), 0, self::propose($task, $left, $this->schedule->now)];
                    }
                }
            }
        }

        return $this->byItself;
    }

    /**
     * What the request does to its works: what somebody has written down, and otherwise what follows by itself.
     *
     * @return array<int, ?array{BigDecimal, int, int}> by work: how much more or less of it, and by how many working days its first and its last day move. Null: it leaves the schedule
     */
    public function works(): array
    {
        if ($this->works !== null) {
            return $this->works;
        }
        [$written, $gone, $byItself, $this->works] = [$this->sums->change->tasks->keyBy('task_id'), $this->gone(), $this->byItself(), []];
        foreach ($this->own() as $id => $task) {
            if (! isset($gone[$task->estimate_line_id]) && $row = $written->get($id)) {
                $this->works[$id] = $row->quantity === null ? null : [decimal($row->quantity), $row->starts, $row->ends];
            } elseif (array_key_exists($id, $byItself)) {
                $this->works[$id] = $byItself[$id];
            }
        }

        return $this->works;
    }

    /** @return Collection<int, ScheduleTask> its own works whose volume and days a person can write, those of one line together. With a line that is taken out its works go, and there is nothing to write */
    public function editable(): Collection
    {
        $gone = $this->gone();

        return $this->own()->reject(fn (ScheduleTask $task) => isset($gone[$task->estimate_line_id]))->groupBy('estimate_line_id', preserveKeys: true)->reduce(fn (Collection $all, Collection $tasks) => $all->union($tasks), collect());
    }

    /** @return array{BigDecimal, string, string} how a work will be: the volume, the first and the last day. Without any volume it leaves the schedule */
    public function shown(ScheduleTask $task): array
    {
        [$new, $starts, $ends] = [$this->foreseen(), $task->day('starts_on'), $task->day('ends_on')];

        return match (true) {
            ! array_key_exists($task->id, $new) => [$task->volume('quantity'), $starts, $ends],
            $new[$task->id] === null => [BigDecimal::zero(), $starts, $ends],
            default => [decimal($new[$task->id][0]), $new[$task->id][1], $new[$task->id][2]],
        };
    }

    /**
     * What is done of a work. A report that waits for the manager is about work that is done as well.
     *
     * @param  bool  $isAlone  no other work is on this line: what went over the plan belongs to it too
     */
    public function done(ScheduleTask $task, bool $isAlone): BigDecimal
    {
        $work = $this->schedule->works[$task->id];

        return $work->done->plus($work->waiting)->plus($isAlone ? $this->schedule->line($task->estimate_line_id)->loose() : 0);
    }

    /**
     * What is kept of the works that stand in a form. What nobody has touched stays as it is, and what follows by itself is not written down: such a work goes on following its line when the volume is put right once more.
     *
     * @param  array<int, array{BigDecimal, string, string}>  $typed  by work, as in shown()
     * @return array<int, array{quantity: ?string, starts: int, ends: int}> together with what was written before about works that do not stand in this form, for Changes::setDays()
     */
    public function kept(array $typed): array
    {
        [$editable, $byItself] = [$this->editable(), $this->byItself()];
        $kept = $this->sums->change->tasks->keyBy('task_id')->intersectByKeys($editable)->map(fn (ChangeTask $row) => $row->only(['quantity', 'starts', 'ends']))->all();
        foreach ($typed as $id => $new) {
            $shown = $this->shown($task = $editable[$id]);
            if ($new[0]->isEqualTo($shown[0]) && ($new[0]->isZero() || array_slice($new, 1) === array_slice($shown, 1))) {
                continue;
            }
            [$row, $alone] = [self::difference($task, ...$new), $byItself[$id] ?? [BigDecimal::zero(), 0, 0]];
            unset($kept[$id]);
            if ($row['quantity'] === null || ! $alone[0]->isEqualTo($row['quantity']) || [$alone[1], $alone[2]] !== [$row['starts'], $row['ends']]) {
                $kept[$id] = $row;
            }
        }

        return $kept;
    }

    /** @return array<int, ?array{string, string, string}> by work, its own ones and those that have to wait for them longer: the volume, the first and the last day as they will be. Null: it leaves the schedule. See Planning::foresee() */
    public function foreseen(): array
    {
        return $this->foreseen ??= Planning::foresee($this->schedule, $this->works());
    }

    /**
     * Works that cannot become what is written about them. Another request may have made the same one smaller or shorter since.
     *
     * @return list<string> why, with the name of the work
     */
    public function impossible(): array
    {
        $found = [];
        foreach (array_filter($this->foreseen()) as $id => [$volume, $from, $to]) {
            $title = "“{$this->tasks[$id]->title}”";
            if (! decimal($volume)->isPositive()) {
                $found[] = "{$title}: işin həcmi sıfırdan böyük olmalıdır. İşləri yenidən bölün.";
            } elseif ($to < $from) {
                $found[] = "{$title}: son gün ilk gündən əvvəl ola bilməz. Tarixləri düzəldin.";
            }
        }

        return $found;
    }

    /** @return Collection<int, ScheduleTask> of its own works those with new days or volumes that wait to be approved: these will be dropped */
    public function dropped(): Collection
    {
        return $this->tasks->only(array_keys(array_intersect_key($this->foreseen(), $this->works())))->filter(fn (ScheduleTask $task) => $task->isChanged());
    }

    /**
     * How much of each line its works will have.
     *
     * @return array<int, BigDecimal> by line of the estimate, only the lines that the request is about
     */
    public function planned(): array
    {
        [$sums, $new, $volumes] = [[], $this->foreseen(), $this->sums->volumes()];
        foreach ($this->tasks as $id => $task) {
            if (isset($volumes[$line = $task->estimate_line_id])) {
                $volume = array_key_exists($id, $new) ? decimal($new[$id][0] ?? 0) : $task->volume('quantity');
                $sums[$line] = $volume->plus($sums[$line] ?? 0);
            }
        }

        return $sums;
    }

    /**
     * The works as people read them, the first days first: those of the request and those that wait for them. Once it is in force it is what the version of the schedule has written down, whatever has moved them since.
     *
     * @return Collection<int, object{id: int, title: string, code: string, unit: string, was: ?array, now: ?array, waits: bool}> the volume, the first and the last day before and after. No days after it: the work leaves the schedule. "waits": it only moves with others
     */
    public static function table(ChangeCheck $check): Collection
    {
        $change = $check->change;
        if (! $change->isOpen()) {
            return collect($change->scheduleVersion?->changes)->map(fn (array $one) => (object) [...Arr::only($one, ['id', 'title', 'code', 'unit', 'was', 'now']), 'waits' => false])->sortBy(fn (object $one) => $one->now[1] ?? $one->was[1])->values();
        }
        [$days, $own] = [$check->days(), $check->days()->works()];

        return collect($days->foreseen())->map(function (?array $new, int $id) use ($days, $own) {
            $task = $days->tasks[$id];

            return (object) [
                'id' => $id, 'title' => $task->title, 'code' => $task->line->code(), 'unit' => $task->line->unit, 'was' => [$task->quantity, $task->day('starts_on'), $task->day('ends_on')], 'now' => $new, 'waits' => ! array_key_exists($id, $own),
            ];
        })->sortBy(fn (object $one) => $one->now[1] ?? $one->was[1])->values();
    }

    /** The last day of the schedule once the request is in force. Null while there is none. */
    public function endsOn(): ?Carbon
    {
        $new = $this->foreseen();
        $last = $this->tasks->reject($this->isOver(...))->map(fn (ScheduleTask $task, int $id) => array_key_exists($id, $new) ? $new[$id][2] ?? null : $task->day('ends_on'))->filter()->max();

        return $last ? Carbon::parse($last) : null;
    }

    /** So many working days more the contract needs if the schedule is to end within it. */
    public function contractDays(): int
    {
        $last = $this->endsOn();
        if ($this->sums->change->source === 'schedule') {
            // Somebody was about to approve a schedule that ends too late, and has asked for these days first. A work that the request itself moves will end as the request says.
            $new = $this->foreseen();
            $wanted = $this->schedule->tasks->reject(fn (ScheduleTask $task) => $task->is_leaving || $this->isOver($task))->map(fn (ScheduleTask $task, int $id) => array_key_exists($id, $new) ? $new[$id][2] ?? null : $task->wantedDay('ends_on'))->filter()->max();
            $last = $wanted ? Carbon::parse($wanted) : $last;
        }
        $contract = $this->sums->change->project->contract;

        return $last && $contract ? max(0, Workdays::number($last) - Workdays::number($contract->endsOn())) : 0;
    }
}
