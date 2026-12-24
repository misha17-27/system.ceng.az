<?php

namespace App\Support;

use App\Models\ScheduleTask;
use Brick\Math\BigDecimal;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;
use Illuminate\Support\Carbon;

/**
 * One work of the plan in force as it stands today: how much of it should be done by now, how much is done, and when it will end if nothing changes.
 * Days are numbers here, see Workdays. Nothing is expected of today before its report is approved.
 */
class PlannedWork
{
    /** What is counted one by one: a door is there or it is not. */
    private const PIECES = ['eded', 'ed', 'dest', 'komplekt', 'kompl', 'cut', 'шт', 'компл', 'комплект'];

    public readonly BigDecimal $quantity;

    public readonly int $start;

    public readonly int $end;

    /** From approved reports. */
    public BigDecimal $done;

    /** Sent and not approved yet. */
    public BigDecimal $waiting;

    /** What should be done by the end of that day and is not in the reports, see LineProgress. Below zero it is ahead of the plan. */
    public BigRational $missing;

    public int $missingBy;

    /** The days of the reports, null while there are none and while it is not all done. */
    public ?string $begunOn = null;

    public ?string $finishedOn = null;

    /** When it will really begin and end. */
    public int $begins;

    public int $ends;

    /** @var array<int, self> what has to end before it, and what waits for it, by work */
    public array $previous = [];

    public array $next = [];

    private readonly int $from;

    private readonly BigDecimal $base;

    private readonly bool $isCounted;

    /** The first working day whose volume is not expected yet: tomorrow once a report of today is approved. */
    public int $now;

    /** The first working day of which nothing is reported yet: what is left goes on from there. */
    public int $goesOn;

    /** @param int $today the first working day that is not over */
    public function __construct(public readonly ScheduleTask $task, private readonly int $today)
    {
        [$this->now, $this->goesOn, $this->missingBy] = [$today, $today, $today - 1];
        $this->quantity = BigDecimal::of($task->quantity);
        [$this->start, $this->end] = [Workdays::from($task->starts_on), Workdays::number($task->ends_on)];
        [$this->from, $this->base] = [Workdays::from($task->from_on), BigDecimal::of($task->from_quantity)];
        [$this->begins, $this->ends] = [$this->start, $this->end];
        $this->done = $this->waiting = BigDecimal::zero();
        $this->missing = BigRational::zero();
        $this->isCounted = in_array(Text::plain($task->line->unit), self::PIECES, true);
    }

    /** How much should be done by the end of that day. The volume is divided equally between the working days. */
    public function plannedBy(int $day): BigDecimal
    {
        return self::rounded($this->exactly($day));
    }

    public function exactly(int $day): BigRational
    {
        $volume = BigRational::of(match (true) {
            $day >= $this->end, $day >= $this->from && $this->base->isGreaterThanOrEqualTo($this->quantity) => $this->quantity,
            $day >= $this->from => $this->rate()->multipliedBy($day - $this->from + 1)->plus($this->base),
            // The days before the plan was changed have brought what was done by then.
            $day >= $this->start => BigRational::of($this->base)->multipliedBy($day - $this->start + 1)->dividedBy($this->from - $this->start),
            // It goes on after a break. Until then nothing more is planned.
            default => $this->from > $this->start ? 0 : $this->base,
        });

        return $this->isCounted && $volume->isLessThan($this->quantity) ? BigRational::of($volume->toScale(0, RoundingMode::Down)) : $volume;
    }

    /** One working day of it. */
    private function rate(): BigRational
    {
        [$left, $days] = [$this->quantity->minus($this->base), $this->end - $this->from + 1];

        // The plan may have been changed after its last day, or when everything was done.
        return $left->isPositive() && $days > 0 ? BigRational::of($left)->dividedBy($days) : BigRational::of($this->quantity)->dividedBy($this->end - $this->start + 1);
    }

    private static function rounded(BigRational $volume): BigDecimal
    {
        return $volume->toScale(4, RoundingMode::HalfUp);
    }

    /** How many working days it takes, a part of a day as a whole one. A few hundredths are only the rounding of the volumes in the reports. */
    private function inDays(BigRational $volume): int
    {
        return $volume->dividedBy($this->rate())->toScale(1, RoundingMode::HalfUp)->toScale(0, RoundingMode::Up)->toInt();
    }

    /** How much should be done by now. */
    public function planned(): BigDecimal
    {
        return $this->plannedBy($this->now - 1);
    }

    /** The last day whose volume is expected by now. */
    public function countedTo(): Carbon
    {
        return Workdays::day($this->now - 1);
    }

    /** How much is to be done on one day of the plan. */
    public function on(int $day): BigDecimal
    {
        return $this->plannedBy($day)->minus($this->plannedBy($day - 1));
    }

    /** Below zero it is ahead of the plan. */
    public function lag(): BigDecimal
    {
        return $this->planned()->minus($this->done);
    }

    /** How much of what should be done by now is done. Null while nothing should be. */
    public function percent(): ?BigDecimal
    {
        $planned = $this->planned();

        return $planned->isPositive() ? $this->done->multipliedBy(100)->dividedBy($planned, 1, RoundingMode::HalfUp) : null;
    }

    /** How much of the whole work is done. */
    public function progress(): BigDecimal
    {
        $percent = $this->done->multipliedBy(100)->dividedBy($this->quantity, 1, RoundingMode::HalfUp);

        // 100% is shown only when everything is done.
        return $percent->isEqualTo(100) && ! $this->isDone() ? BigDecimal::of('99.9') : $percent;
    }

    /** What the reports say, approved or not. A report that waits for the manager is no reason to call anyone. */
    private function reported(): BigDecimal
    {
        return $this->done->plus($this->waiting);
    }

    public function isDone(): bool
    {
        return $this->done->isGreaterThanOrEqualTo($this->quantity);
    }

    /** All of it is in the reports. */
    public function isReported(): bool
    {
        return $this->reported()->isGreaterThanOrEqualTo($this->quantity);
    }

    public function hasBegun(): bool
    {
        return $this->reported()->isPositive();
    }

    /** The estimate does not have this work any more: nothing is expected of it. */
    public function isGone(): bool
    {
        return $this->task->line->isRemoved();
    }

    /** Something is still to be done. Once the building is handed over, nothing is expected any more. */
    public function isOpen(): bool
    {
        return ! $this->isGone() && ! $this->isReported() && $this->task->project->isGoingOn();
    }

    /** Working days that are lost so far. No work goes exactly by the plan: it is behind when a tenth of what should be done is missing, or as much as is done in a day. Before its first day nobody expects anything. */
    public function daysBehind(): int
    {
        $isMuch = $this->missing->multipliedBy(10)->isGreaterThan($this->exactly($this->missingBy)) || $this->missing->isGreaterThanOrEqualTo($this->rate());

        return $this->isOpen() && $this->today > $this->start && $this->missing->isPositive() && $isMuch ? max(1, $this->inDays($this->missing)) : 0;
    }

    /**
     * When it will really begin and end if the rest is done as fast as it was planned.
     *
     * @param  int  $after  the last day of what has to end before it
     */
    public function expect(int $after): void
    {
        if (! $this->isOpen()) {
            return;
        }
        if (! $this->hasBegun()) {
            // It may well go on if nothing of it has to be ready yet.
            $this->begins = max($this->start, $this->missing->isPositive() ? $this->today : 0, $after + 1);
            $this->ends = $this->begins + $this->end - $this->start;
        } elseif ($this->today <= $this->end || ! $this->missing->isPositive()) {
            $this->ends = $this->end + $this->daysBehind();
        } else {
            $this->ends = $this->goesOn - 1 + max(1, $this->inDays(BigRational::of($this->quantity)->minus($this->reported())));
        }
    }

    /** How many working days later than planned it will end. */
    public function delay(): int
    {
        return $this->isOpen() ? max(0, $this->ends - $this->end) : 0;
    }

    public function state(): string
    {
        return match (true) {
            $this->isGone() => 'gone',
            $this->isDone() => 'done',
            ! $this->task->project->isGoingOn() => 'left',
            $this->isReported() => 'working',
            $this->today > $this->end && $this->missing->isPositive() => 'late',
            $this->hasBegun() => $this->daysBehind() > 0 ? 'behind' : 'working',
            $this->today > $this->start && $this->missing->isPositive() => 'unbegun',
            default => 'new',
        };
    }

    /** It should have begun, gone on faster or ended. */
    public function isLate(): bool
    {
        return in_array($this->state(), ['unbegun', 'behind', 'late'], true);
    }

    /** "Dam örtüyü (B01-5)" */
    public function title(): string
    {
        return "{$this->task->title} ({$this->task->line->code()})";
    }

    public function beginsOn(): Carbon
    {
        return Workdays::day($this->begins);
    }

    public function endsOn(): Carbon
    {
        return Workdays::day($this->ends);
    }
}
