<?php

namespace App\Support\Schedule;

use App\Models\Approval;
use App\Models\ChangeAnswer;
use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\Preparation;
use App\Models\Project;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\ScheduleTask;
use App\Models\User;
use App\Support\Approval\Clearance;
use App\Support\Supply\Supply;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * What has to be seen to in one project: works that are about to begin or do not go by the plan, the materials they need, and what the suppliers still have to bring.
 * The pages show it, and Notices::warnings() tells the people about it.
 */
class Warnings
{
    /** Everyone is reminded this many days before. Each of these days makes the reminder new again, and once the last day has passed, every day does. */
    private const DAYS = [0, 1, 3, 7];

    /** @var ?Collection<int, Preparation> what should be ready on the site by today and is not, the longest late first */
    private ?Collection $unprepared = null;

    /** @param ?Schedule $schedule null for a project whose works do not matter any more: only what was ordered may still come */
    private function __construct(private readonly Project $project, private readonly ?Schedule $schedule) {}

    /**
     * @param  ?Schedule  $schedule  if somebody has counted it already
     * @param  ?Collection<int, ScheduleTask>  $tasks  if somebody has read its works, see Schedule
     */
    public static function of(Project $project, ?Schedule $schedule = null, ?Collection $tasks = null): self
    {
        return new self($project, $project->isGoingOn() ? $schedule ?? new Schedule($project, tasks: $tasks) : null);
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
        return Workdays::daysBetween(today(), $day);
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
        return $this->late()->concat($this->soon());
    }

    /** @return Collection<int, Warning> what should have begun, gone on faster or ended */
    public function late(): Collection
    {
        return collect($this->schedule?->late()->map($this->lateWork(...)))->values();
    }

    /** @return Collection<int, Warning> */
    private function soon(): Collection
    {
        [$today, $last] = [today()->format('Y-m-d'), today()->addDays(max(self::DAYS))->format('Y-m-d')];
        // One that should have begun and has nothing to show yet may well go by the plan, see LineProgress::compare().
        $isSoon = fn (PlannedWork $work) => $work->task->day('starts_on') >= $today && $work->task->day('starts_on') <= $last && $work->state() === 'new';

        return collect($this->schedule?->works->filter($isSoon)->map(function (PlannedWork $work) {
            [$day, $lacks] = [$work->task->starts_on, $this->lacks($work)];

            return new Warning("start{$work->task->id}", $work->title(), self::when($day).' başlamalıdır'.($lacks ? '. Hazır deyil: '.implode('; ', $lacks) : ''), $day, self::mark($day), $lacks !== [], $work, shared: $this->siteLacks($work)[0] ?? null);
        }))->values();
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
        $previous = collect($work->previous)->filter(fn (PlannedWork $before) => $before->isOpen() && ($isToday || $before->ends >= $work->start))->map(fn (PlannedWork $before) => "“{$before->task->titleBeside($work->task->line->site_id)}” bitməyib");
        $materials = $this->schedule->materials()->filter(fn (WorkMaterial $need) => $need->work === $work && ! in_array($need->state(), $isToday ? ['ready'] : ['ready', 'coming'], true))
            ->map(fn (WorkMaterial $need) => "{$need->item()->name} ".qty($need->needed->minus($need->here))." {$need->item()->unit} sahədə yoxdur");

        return [...$this->siteLacks($work), ...$previous->values(), ...$materials->values()];
    }

    /** @return list<string> what holds back a work that nothing goes before: it waits for the site itself. A long list would hide everything else, so those that wait longest stand for it. */
    private function siteLacks(PlannedWork $work): array
    {
        if ($work->previous) {
            return [];
        }
        $this->unprepared ??= Preparation::open()->with('responsible')->where('project_id', $this->project->id)->where('planned_on', '<', day_after(today()->format('Y-m-d')))->orderBy('planned_on')->orderBy('id')->get();
        $open = $this->unprepared->filter(fn (Preparation $one) => $work->task->starts_on->isToday() || $one->state() === 'late');
        $said = $open->take(3)->map(fn (Preparation $one) => "{$one->title} ({$one->responsible->full_name})")->implode(', ');

        return $open->isEmpty() ? [] : ["hazırlıq işləri bitməyib: {$said}".($open->count() > 3 ? ' və daha '.($open->count() - 3).' iş' : '')];
    }

    /** Something is ready on the site, or has to be made ready. The schedule is read again only while a work that waits for the site begins soon, see siteLacks(). */
    public static function siteChanged(Project $project): void
    {
        $last = today()->addDays(max(self::DAYS))->format('Y-m-d');
        if (ScheduleTask::present()->where('project_id', $project->id)->where('starts_on', '>=', today()->format('Y-m-d'))->where('starts_on', '<', day_after($last))
            ->whereDoesntHave('previous', fn (Builder $query) => $query->whereNotNull('quantity'))->exists()) {
            Project::mustWarn();
        }
    }

    /** @return Collection<int, Warning> what nobody has ordered and what has to be bought soon, the last day first */
    public function purchases(): Collection
    {
        return collect($this->schedule?->materials())->filter(fn (WorkMaterial $need) => $need->missing->isPositive())->map(function (WorkMaterial $need) {
            $mark = self::mark($day = $need->buyBy());
            $isMissed = $day->isBefore(today());

            // Too little is agreed to: that is no "there is none".
            $approval = $need->lacksApproval() ? '. Sifarişçinin təsdiqi'.($need->approval === 'used' ? ': ' : ' yoxdur: ').Str::lcfirst(Clearance::STATES[$need->approval]) : '';

            return $mark === null ? null : self::about($need, 'buy', qty($need->missing)." {$need->item()->unit} alınmalıdır, son alış günü ".($isMissed ? "{$day->format('d.m.Y')} keçib" : self::said($day)).($need->lacksTerm() ? ' (çatdırılma müddəti yazılmayıb)' : '').$approval, $day, $mark, $isMissed);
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
        return new Warning("{$key}{$need->row->id}", "{$need->item()->name} ({$need->item()->code()})", "{$risk}. İş: {$need->work->task->titleBeside($need->item()->site_id)}, {$need->work->task->starts_on->format('d.m.Y')}", $day, $mark, $isProblem, $need->work, $need);
    }

    /** @return Collection<string, Warning> what is put aside for the wrong building, by position, see PutAside */
    public function reserves(): Collection
    {
        return $this->schedule ? PutAside::wrongly($this->project, $this->schedule->materials()) : collect();
    }

    /**
     * What reserves() says about one position.
     *
     * @param  Collection<int, WorkMaterial>  $needs  what the works need of it, see Reserves::queue()
     */
    public static function ofReserve(Project $project, string $ref, Collection $needs): ?Warning
    {
        return $project->isGoingOn() ? PutAside::wrongly($project, $needs, $ref)->get($ref) : null;
    }

    /** @return Collection<int, Warning> orders that will come soon or should have come, the first day first */
    public function deliveries(): Collection
    {
        $waiting = self::waiting($this->schedule?->materials() ?? []);

        return PurchaseOrder::with('supplier')->findMany(self::undelivered($this->project, null))->toBase()->map(fn (PurchaseOrder $order) => self::delivery($order, $waiting[$order->id] ?? null))
            ->filter()->sortBy(fn (Warning $warning) => [$warning->day->format('Y-m-d'), $warning->order->id])->values();
    }

    /** What deliveries() says about one order. */
    public static function ofOrder(PurchaseOrder $order): ?Warning
    {
        $items = $order->lines->map(fn (PurchaseOrderLine $line) => $line->requestLine->item())->toBase();
        if (! self::undelivered($order->project, $items->map(fn (EstimateLine|ExtraMaterial $item) => $item->ref())->all())->contains($order->id)) {
            return null;
        }

        return self::delivery($order, self::waiting(Schedule::needsIn($order->project, $items))[$order->id] ?? null);
    }

    /**
     * @param  ?array<string>  $refs  null for the whole project
     * @return Collection<int, int> the orders of which something still has to come
     */
    private static function undelivered(Project $project, ?array $refs): Collection
    {
        return Supply::arriving($project->id, $refs)->filter(fn (object $line) => $line->left->isPositive())->pluck('order_id')->unique();
    }

    /**
     * @param  iterable<WorkMaterial>  $needs
     * @return array<int, WorkMaterial> by order: for which work it is needed first
     */
    private static function waiting(iterable $needs): array
    {
        $waiting = [];
        foreach ($needs as $need) {
            foreach (array_keys($need->orders) as $id) {
                if (! isset($waiting[$id]) || $need->arriveBy()->isBefore($waiting[$id]->arriveBy())) {
                    $waiting[$id] = $need;
                }
            }
        }

        return $waiting;
    }

    /** For those of the customer who may answer, from the moment it is sent. */
    public static function question(Approval $approval): Warning
    {
        $day = $approval->decide_by;
        $isLate = $day->isBefore(today());

        return new Warning("ask{$approval->id}", Str::limit($approval->name(), 150), $isLate ? "qərarınız {$day->format('d.m.Y')} tarixinə qədər lazım idi" : 'qərarınız '.self::until($day).' lazımdır', $day, self::mark($day) ?? 'sent', $isLate);
    }

    /**
     * For the manager, who can ask the customer by phone. Null while there is time, and on the day when it was sent.
     *
     * @param  Collection<int, User>  $representatives
     */
    public static function unanswered(Approval $approval, Collection $representatives): ?Warning
    {
        if (null === ($mark = self::mark($day = $approval->decide_by)) || $approval->sent_at->isToday()) {
            return null;
        }
        $isLate = $day->isBefore(today());
        $said = ['sifarişçi hələ cavab verməyib', $isLate ? "son tarix {$day->format('d.m.Y')} keçib" : "qərar ".self::until($day).' lazımdır', $approval->seen_at ? 'baxıb: '.$approval->viewer->full_name : 'hələ baxmayıb'];
        $phones = $representatives->map(fn (User $person) => trim("{$person->full_name} {$person->phone}"))->implode(', ');

        $risk = implode(', ', $said).'. '.($phones === '' ? 'Cavab verəcək nümayəndə seçilməyib' : "Nümayəndə: {$phones}");
        // Whom to call stands at the end, and a long notice loses its end, see Notices::data(). So the name of the product gives way.
        $name = Str::limit($approval->name(), max(30, 205 - mb_strlen($risk)));

        return new Warning("due{$approval->id}", "{$approval->title()}, {$name}", $risk, $day, $mark, $isLate);
    }

    /** For those of the customer who may agree to another sum or another last day of the contract, from the moment the sheet is sent. */
    public static function agreement(ChangeAnswer $sheet): Warning
    {
        $isLate = ($day = $sheet->answer_by)->isBefore(today());

        return new Warning("agree{$sheet->id}", "{$sheet->change->title()}, ".Str::limit($sheet->what, 130), $isLate ? "cavabınız {$day->format('d.m.Y')} tarixinə qədər lazım idi" : 'cavabınız '.self::until($day).' lazımdır', $day, self::mark($day) ?? 'sent', $isLate);
    }

    /**
     * For the manager and the director, who can ask the customer by phone. Null as long as the last day has not passed.
     *
     * @param  Collection<int, User>  $representatives
     */
    public static function unagreed(ChangeAnswer $sheet, Collection $representatives): ?Warning
    {
        if (! ($day = $sheet->answer_by)->isBefore(today())) {
            return null;
        }
        $phones = $representatives->map(fn (User $person) => trim("{$person->full_name} {$person->phone}"))->implode(', ');
        $risk = "sifarişçi cavab verməyib, son tarix {$day->format('d.m.Y')} keçib, ".($sheet->seen_at ? "baxıb: {$sheet->viewer->full_name}" : 'hələ baxmayıb').'. '.($phones === '' ? 'Cavab verəcək nümayəndə seçilməyib' : "Nümayəndə: {$phones}");

        return new Warning("agreedue{$sheet->id}", $sheet->change->title(), $risk, $day, self::mark($day), true);
    }

    /** A rule of the customer's that may have stopped working, and nothing else would show it. */
    public static function idleRule(string $section): Warning
    {
        return new Warning("rule{$section}", "“{$section}”", 'smetada bu bölmə üzrə material yoxdur. Adı dəyişibsə, sifarişçinin təsdiqi üçün yeni adı ilə seçilməlidir', today(), 'lost', true);
    }

    /** "bu gün", "sabaha qədər", "28.12.2026 tarixinə qədər" */
    private static function until(CarbonInterface $day): string
    {
        return match (self::daysTo($day)) {
            0 => 'bu gün',
            1 => 'sabaha qədər',
            default => "{$day->format('d.m.Y')} tarixinə qədər",
        };
    }

    /** Null while there is nothing to say about it. */
    private static function delivery(PurchaseOrder $order, ?WorkMaterial $need): ?Warning
    {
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
        };
        if ($need && ($isLate || $order->expected_on === null)) {
            $risk .= ". “{$need->work->task->titleBeside($need->item()->site_id)}” işi üçün {$need->item()->name} ".(isset($need->late[$order->id]) ? qty($need->late[$order->id])." {$need->item()->unit} " : '')."{$need->arriveBy()->format('d.m.Y')} tarixinə qədər lazımdır";
        }

        return new Warning("order{$order->id}", "Sifariş № {$order->number}, {$order->supplier->name}", $risk, $day, $mark, $isLate, $need?->work, $need, $order);
    }
}
