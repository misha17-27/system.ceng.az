<?php

namespace App\Support\Change;

use App\Models\ScheduleTask;
use App\Support\Schedule\Planning;
use App\Support\Schedule\Schedule;
use App\Support\Schedule\Workdays;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/** What a request does to the works of the schedule, and how many days more the contract needs because of that. It comes into force together with the request, see Planning::enact(). */
class ChangeDays
{
    public readonly Schedule $schedule;

    /** @var Collection<int, ScheduleTask> the works in force by id. What nobody has approved yet is no part of the plan */
    private readonly Collection $tasks;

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

    /**
     * What the request does to its works: what somebody has written down, and otherwise what follows by itself. The only work of a line takes its new volume at its own speed, and with a line that is taken out its works go.
     * Between several works of one line only a person can divide it.
     *
     * @return array<int, ?array{BigDecimal, int, int}> by work: how much more or less of it, and by how many working days its first and its last day move. Null: it leaves the schedule
     */
    public function works(): array
    {
        if ($this->works !== null) {
            return $this->works;
        }
        $written = $this->sums->change->tasks->keyBy('task_id');
        $gone = $this->sums->rows->where('what', 'remove')->pluck('estimate_line_id')->flip();
        $volumes = $this->sums->volumes();
        $this->works = [];
        foreach ($this->own()->groupBy('estimate_line_id') as $line => $tasks) {
            foreach ($tasks as $task) {
                if (isset($gone[$line])) {
                    $this->works[$task->id] = null;
                } elseif ($row = $written->get($task->id)) {
                    $this->works[$task->id] = $row->quantity === null ? null : [decimal($row->quantity), $row->starts, $row->ends];
                } elseif ($tasks->count() === 1 && isset($volumes[$line])) {
                    [$now, $plan] = [$task->volume('quantity'), $task->line->plan()];
                    $new = $plan->plus($volumes[$line]);
                    // It may be only a part of the line, and then the rest is not planned yet.
                    $volume = $now->isEqualTo($plan) ? $new : BigDecimal::min($now, $new);
                    if ($volume->isPositive() && ! $volume->isEqualTo($now)) {
                        $this->works[$task->id] = [$volume->minus($now), 0, self::propose($task, $volume, $this->schedule->now)];
                    }
                }
            }
        }

        return $this->works;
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

    /** The last day of the schedule once the request is in force. Null while there is none. */
    public function endsOn(): ?Carbon
    {
        $new = $this->foreseen();
        $last = $this->tasks->reject(fn (ScheduleTask $task) => $task->line->isRemoved())->map(fn (ScheduleTask $task, int $id) => array_key_exists($id, $new) ? $new[$id][2] ?? null : $task->day('ends_on'))->filter()->max();

        return $last ? Carbon::parse($last) : null;
    }

    /** So many working days more the contract needs if the schedule is to end within it. */
    public function contractDays(): int
    {
        $last = $this->endsOn();
        if ($this->sums->change->source === 'schedule') {
            // Somebody was about to approve a schedule that ends too late, and has asked for these days first.
            $wanted = $this->schedule->tasks->reject(fn (ScheduleTask $task) => $task->is_leaving || $task->line->isRemoved())->map(fn (ScheduleTask $task) => $task->wantedDay('ends_on'))->max();
            $last = $wanted ? Carbon::parse(max($wanted, $last?->format('Y-m-d') ?? '')) : $last;
        }
        $contract = $this->sums->change->project->contract;

        return $last && $contract ? max(0, Workdays::number($last) - Workdays::number($contract->endsOn())) : 0;
    }
}
