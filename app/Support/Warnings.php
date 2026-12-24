<?php

namespace App\Support;

use App\Models\Project;
use App\Models\PurchaseOrder;
use Brick\Math\BigDecimal;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * What has to be seen to in one project: works that are about to begin or do not go by the plan, the materials they need, and what the suppliers still have to bring.
 * The pages show it, and Notices::warnings() tells the people about it.
 */
class Warnings
{
    /** Everyone is reminded this many days before. Each of these days makes the reminder new again, and once the last day has passed, every day does. */
    private const DAYS = [0, 1, 3, 7];

    /** @param ?Schedule $schedule null for a project whose works do not matter any more: only what was ordered may still come */
    private function __construct(private readonly Project $project, private readonly ?Schedule $schedule) {}

    /** @param ?Schedule $schedule if somebody has counted it already */
    public static function of(Project $project, ?Schedule $schedule = null): self
    {
        return new self($project, $project->isGoingOn() ? $schedule ?? new Schedule($project) : null);
    }

    /**
     * @param  bool  $goesOn  whether everyone is asked again every day once that day has passed
     * @return ?string null while there is time
     */
    private static function mark(CarbonInterface $day, bool $goesOn = true): ?string
    {
        $left = self::daysTo($day);
        if ($left < 0 && $goesOn) {
            return today()->format('Y-m-d');
        }
        $step = collect(self::DAYS)->first(fn (int $step) => $left <= $step);

        // If it is another day than before, that is news as well.
        return $step === null ? null : "{$day->format('Y-m-d')} {$step}";
    }

    private static function daysTo(CarbonInterface $day): int
    {
        return (int) today()->diffInDays($day->copy()->startOfDay());
    }

    /** "bu gün", "sabah", "28.12.2026 tarixində" */
    private static function when(CarbonInterface $day): string
    {
        return in_array(self::daysTo($day), [0, 1], true) ? self::said($day) : $day->format('d.m.Y').' tarixində';
    }

    /** "bu gün", "sabah", "28.12.2026" */
    private static function said(CarbonInterface $day): string
    {
        return match (self::daysTo($day)) {
            0 => 'bu gün',
            1 => 'sabah',
            default => $day->format('d.m.Y'),
        };
    }

    /** @return Collection<int, Warning> the worst first: what is late, then what begins soon */
    public function works(): Collection
    {
        $late = $this->schedule?->late()->map(fn (PlannedWork $work) => $this->lateWork($work)) ?? collect();
        // One that should have begun and has nothing to show yet may well go by the plan, see LineProgress::compare().
        $soon = $this->schedule?->works->filter(fn (PlannedWork $work) => $work->state() === 'new' && ! $work->task->starts_on->isBefore(today()))->map(function (PlannedWork $work) {
            $mark = self::mark($day = $work->task->starts_on);
            $lacks = $mark === null ? [] : $this->lacks($work);

            return $mark === null ? null : new Warning("start{$work->task->id}", $work->title(), self::when($day).' başlamalıdır'.($lacks ? '. Hazır deyil: '.implode('; ', $lacks) : ''), $day, $mark, $lacks !== [], $work);
        })->filter() ?? collect();

        return $late->values()->concat($soon->values());
    }

    private function lateWork(PlannedWork $work): Warning
    {
        $left = qty($work->quantity->minus($work->done))." {$work->task->line->unit}";
        [$day, $risk] = match ($work->state()) {
            'unbegun' => [$work->task->starts_on, "{$work->task->starts_on->format('d.m.Y')} tarixində başlamalı idi"],
            'behind' => [$work->task->ends_on, qty($work->lag())." {$work->task->line->unit} geri qalır, planın ".qty($work->percent()).'%-i görülüb'],
            default => [$work->task->ends_on, "{$work->task->ends_on->format('d.m.Y')} tarixində bitməli idi, {$left} qalıb"],
        };
        $risk .= ". Gözlənilən bitmə: {$work->endsOn()->format('d.m.Y')}".($work->next ? '. Bu işi gözləyir: '.count($work->next).' iş' : '');

        return new Warning("late{$work->task->id}", $work->title(), $risk, $day, today()->format('Y-m-d'), true, $work);
    }

    /** @return list<string> what has to be ready before the work begins and will not be. What goes by the plan is named only when the day has come. */
    private function lacks(PlannedWork $work): array
    {
        $isToday = $work->task->starts_on->isToday();
        $previous = collect($work->previous)->filter(fn (PlannedWork $before) => $before->isOpen() && ($isToday || $before->ends >= $work->start))->map(fn (PlannedWork $before) => "“{$before->task->title}” bitməyib");
        $materials = $this->schedule->materials()->filter(fn (WorkMaterial $need) => $need->work === $work && ! in_array($need->state(), $isToday ? ['ready'] : ['ready', 'coming'], true))
            ->map(fn (WorkMaterial $need) => "{$need->item()->name} ".qty($need->needed->minus($need->here))." {$need->item()->unit} sahədə yoxdur");

        return [...$previous->values(), ...$materials->values()];
    }

    /** @return Collection<int, Warning> what nobody has ordered and what has to be bought soon, the last day first */
    public function purchases(): Collection
    {
        return collect($this->schedule?->materials())->filter(fn (WorkMaterial $need) => $need->missing->isPositive())->map(function (WorkMaterial $need) {
            $mark = self::mark($day = $need->buyBy());
            $isMissed = $day->isBefore(today());

            return $mark === null ? null : self::about($need, 'buy', qty($need->missing)." {$need->item()->unit} alınmalıdır, son alış günü ".($isMissed ? "{$day->format('d.m.Y')} keçib" : self::said($day)).($need->lacksTerm() ? ' (çatdırılma müddəti yazılmayıb)' : ''), $day, $mark, $isMissed);
        })->filter()->values();
    }

    /** @return Collection<int, Warning> what is ordered and will come too late */
    public function delays(): Collection
    {
        return collect($this->schedule?->materials())->filter(fn (WorkMaterial $need) => $need->delayed->isPositive())->map(function (WorkMaterial $need) {
            $day = $need->arriveBy();
            // Whoever waits for a supplier who is late asks again every day. If the supplier only keeps to a later day, nothing is new until that day is another one.
            $mark = $need->isOverdue() ? today()->format('Y-m-d') : implode(' ', $need->orders).' '.(self::mark($day, false) ?? 'known');

            return self::about($need, 'delay', qty($need->delayed)." {$need->item()->unit} ".($need->isOverdue() ? 'gecikir' : 'gec gələcək').", {$day->format('d.m.Y')} tarixinə qədər sahədə olmalıdır", $day, $mark, true);
        })->values();
    }

    private static function about(WorkMaterial $need, string $key, string $risk, CarbonInterface $day, string $mark, bool $isProblem): Warning
    {
        return new Warning("{$key}{$need->row->id}", "{$need->item()->name} ({$need->item()->code()})", "{$risk}. İş: {$need->work->task->title}, {$need->work->task->starts_on->format('d.m.Y')}", $day, $mark, $isProblem, $need->work, $need);
    }

    /** @return Collection<int, Warning> orders that will come soon or should have come, the first day first */
    public function deliveries(): Collection
    {
        // The work that needs it first, by order.
        $waiting = [];
        foreach ($this->schedule?->materials() ?? [] as $need) {
            foreach (array_keys($need->orders) as $id) {
                if (! isset($waiting[$id]) || $need->arriveBy()->isBefore($waiting[$id]->arriveBy())) {
                    $waiting[$id] = $need;
                }
            }
        }
        $left = Supply::arriving($this->project->id, null)->filter(fn (object $line) => $line->left->isPositive())->pluck('order_id')->unique();

        return PurchaseOrder::with('supplier')->findMany($left)->toBase()->map(function (PurchaseOrder $order) use ($waiting) {
            $need = $waiting[$order->id] ?? null;
            $isLate = $order->expected_on?->isBefore(today()) || $need && ($order->expected_on ?? today())->isAfter($need->arriveBy());
            $days = collect([$order->expected_on, $need?->arriveBy()])->filter()->sort();
            if ($days->isEmpty()) {
                return null;
            }
            $day = $days->first();
            // The work should have had it already, but it comes on the day that was agreed: then that one is waited for.
            $next = $order->expected_on?->isBefore(today()) || $order->expected_on === null ? $day : $days->first(fn (CarbonInterface $one) => ! $one->isBefore(today()));
            $mark = self::mark($next) ?? ($isLate ? self::mark($day, false) ?? 'known' : null);
            if ($mark === null) {
                return null;
            }
            $risk = match (true) {
                $order->expected_on === null => 'çatdırılma tarixi yazılmayıb',
                $order->expected_on->isBefore(today()) => "{$order->expected_on->format('d.m.Y')} tarixində gəlməli idi",
                default => self::when($order->expected_on).' gəlməlidir',
            }.($need && ($isLate || $order->expected_on === null) ? ". “{$need->work->task->title}” işi üçün {$need->arriveBy()->format('d.m.Y')} tarixinə qədər lazımdır" : '');

            return new Warning("order{$order->id}", "Sifariş № {$order->number}, {$order->supplier->name}", $risk, $day, $mark, $isLate, $need?->work, $need, $order);
        })->filter()->sortBy(fn (Warning $warning) => [$warning->day->format('Y-m-d'), $warning->order->id])->values();
    }
}
