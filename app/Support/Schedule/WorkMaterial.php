<?php

namespace App\Support\Schedule;

use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\Project;
use App\Models\ScheduleMaterial;
use App\Models\ScheduleTask;
use App\Support\Approval\Clearance;
use App\Support\Drawing\DrawingCheck;
use App\Support\Supply\Handed;
use App\Support\Supply\Items;
use App\Support\Supply\ItemStock;
use App\Support\Supply\Kept;
use App\Support\Supply\Reserves;
use App\Support\Supply\Supply;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What one work still needs of one material, by which day, and whether it is there or will come in time. The work that begins first is served first:
 * from what is on hand, then from the orders in the order of their days. What of the general material is meant for one building, or on its way there, is for its works alone. Days are numbers here, see Workdays.
 */
class WorkMaterial
{
    public const STATES = ['ready' => 'Yerindədir', 'coming' => 'Yoldadır', 'delayed' => 'Gec gələcək', 'short' => 'Alınmalıdır', 'missed' => 'Alış vaxtı keçib'];

    /** What is left of the work needs so much, without what it has had at a receipt already. */
    public BigDecimal $needed;

    /** On the site or in the store. */
    public BigDecimal $here;

    /** Of that, what only its own building may have: general material that is kept for it or was handed out for it. */
    public BigDecimal $own;

    /** What all the works of its building together leave of that. */
    public BigDecimal $spare;

    /** Ordered, and it will be there in time. */
    public BigDecimal $coming;

    /** Ordered, but it is late already or will come too late. */
    public BigDecimal $delayed;

    /** Neither here nor ordered. */
    public BigDecimal $missing;

    /** Of that, asked for already. */
    public BigDecimal $asked;

    /** @var array<int, ?string> the orders it waits for, and when they are expected */
    public array $orders = [];

    /** @var array<int, BigDecimal> which of them hold it up, and with how much of it */
    public array $late = [];

    /** @var list<string> the positions under which the same material stands, its own among them */
    public array $refs = [];

    /** When it has to be on the site. */
    public readonly int $day;

    /** The last day to buy it. */
    public int $buyBy;

    /** @var array{int, int, int} whoever stands first in this order is served first. The last day to buy may still change, but not who has got what */
    public readonly array $turn;

    /**
     * @param  string  $approval  whether the customer has agreed to it, see Clearance::state()
     * @param  ?int  $question  where the customer is asked about it
     */
    public function __construct(public readonly ScheduleMaterial $row, public readonly PlannedWork $work, public string $approval = 'free', public ?int $question = null)
    {
        $this->needed = $row->neededFor(BigDecimal::max($work->quantity->minus($work->done), 0));
        $this->day = $work->start - $row->days_before;
        // Once the customer has agreed, nobody waits for that any more.
        $this->buyBy = $this->day - $row->lead() + ($approval === 'approved' ? $row->approval_days : 0);
        $this->turn = [$this->day, $this->buyBy, $row->id];
        $this->here = $this->own = $this->spare = $this->coming = $this->delayed = $this->asked = BigDecimal::zero();
        $this->missing = $this->needed;
    }

    /**
     * For everything that is not finished, the first to be bought first.
     *
     * @param  ?array<string>  $refs  only these positions, with all that is counted together with them. Null for all
     * @param  ?DrawingCheck  $check  what the drawings say about these positions, see Schedule::together(). Null if they say nothing
     * @param  bool  $isShared  false: as if nobody else needed anything of what the customer has agreed to
     * @return Collection<int, self>
     */
    public static function of(Schedule $schedule, ?array $refs = null, ?DrawingCheck $check = null, bool $isShared = true): Collection
    {
        $works = $schedule->works->filter(fn (PlannedWork $work) => $work->isOpen());
        if ($works->isEmpty()) {
            return collect();
        }
        $rows = ScheduleMaterial::whereIntegerInRaw(aside('task_id', $refs !== null), $works->keys())->tap(fn (Builder $query) => Supply::only($query->getQuery(), 'schedule_materials', $refs))->orderBy('id')->get()->toBase();
        // Most works need the very material that the estimate names in their line.
        ScheduleMaterial::loadItems($schedule->project, $rows, $schedule->tasks->mapWithKeys(fn (ScheduleTask $task) => [$task->estimate_line_id => $task->line])->all());
        $clearance = Clearance::in($schedule->project, $rows->map(fn (ScheduleMaterial $row) => $row->item()));
        $all = $rows->map(fn (ScheduleMaterial $row) => new self($row->setRelation('task', $works[$row->task_id]->task), $works[$row->task_id], $state = $clearance->state($row->item()), $clearance->questionId($row->item(), $state)))
            ->filter(fn (self $need) => $need->needed->isPositive() && ! $need->row->isGone())
            ->sortBy(fn (self $need) => [$need->buyBy, $need->day, $need->row->id])->values();
        if ($all->isEmpty()) {
            return $all;
        }
        $items = $all->map(fn (self $need) => $need->item())->unique(fn (EstimateLine|ExtraMaterial $item) => $item->ref());
        $check = $refs === null ? DrawingCheck::shared($schedule->project, $items) : $check;
        $heaps = self::heaps($items, $check);
        $codes = array_map(strval(...), array_keys($heaps));
        if (($all = self::withoutPoured($schedule, $all, $heaps, Poured::uncounted($schedule->project, $heaps, $refs === null)))->isEmpty()) {
            return $all;
        }
        self::giveOut($schedule->project, $all->sortBy(fn (self $need) => $need->turn), $heaps, $check?->wanting($items) ?? $items->mapWithKeys(fn (EstimateLine|ExtraMaterial $item) => [$item->ref() => ['item' => $item]])->all());
        // What the customer has agreed to is shared out as well, among all the places that it was agreed to for. Whoever gets less than is missing waits for another answer.
        $agreed = $all->filter(fn (self $need) => $isShared && $need->approval === 'approved' && $need->missing->isPositive());
        if ($refs !== null && $others = array_diff($clearance->alongside($agreed->map(fn (self $need) => $need->item())), $codes)) {
            $agreed = $agreed->concat($schedule->needsBeside(Items::many($schedule->project, $others))->filter(fn (self $need) => $need->approval === 'approved' && $need->missing->isPositive() && $agreed->contains('question', $need->question)));
        }
        $left = $clearance->left($schedule->project, $agreed->map(fn (self $need) => $need->item()));
        foreach ($agreed->sortBy(fn (self $need) => $need->turn) as $need) {
            [$id, $rest] = [$need->question, $left[$need->question]];
            if ($need->missing->isGreaterThan($rest)) {
                $need->approval = $clearance->stateOfMore($need->item());
                $need->question = $clearance->questionId($need->item(), $need->approval);
                $need->buyBy -= $need->row->approval_days;
            }
            $left[$id] = BigDecimal::max($rest->minus($need->missing), 0);
        }

        return $all->sortBy(fn (self $need) => [$need->buyBy, $need->day, $need->row->id])->values();
    }

    /**
     * The same material may stand under several codes. Then it is one heap for all of them.
     *
     * @param  Collection<int, EstimateLine|ExtraMaterial>  $items
     * @param  ?DrawingCheck  $check  what the drawings say about them, see DrawingCheck::shared()
     * @return array<string, string> heap by position
     */
    public static function heaps(Collection $items, ?DrawingCheck $check): array
    {
        $heaps = [];
        foreach ($check?->codes($items) ?? $items->mapWithKeys(fn (EstimateLine|ExtraMaterial $item) => [$item->ref() => [$item->ref()]]) as $ref => $same) {
            $known = array_values(array_unique(array_filter(array_map(fn (string $one) => $heaps[$one] ?? null, $same))));
            $heap = $known[0] ?? (string) $ref;
            if (count($known) > 1) {
                $heaps = array_map(fn (string $one) => in_array($one, $known, true) ? $heap : $one, $heaps);
            }
            foreach ($same as $one) {
                $heaps[$one] = $heap;
            }
        }

        return $heaps;
    }

    /**
     * What there is, what is on its way and what has been asked for goes to the works in this order. What of it is meant for one building goes to its works alone, and it is the same
     * before the goods have come and after that: otherwise the others would hear on the last day that they do not get what they were promised.
     *
     * @param  Collection<int, self>  $needs  the work that begins first stands first
     * @param  array<string, string>  $heaps  see heaps()
     * @param  array<string, array{item: EstimateLine|ExtraMaterial}>  $goods  all these positions
     */
    private static function giveOut(Project $project, Collection $needs, array $heaps, array $goods): void
    {
        $codes = array_map(strval(...), array_keys($heaps));
        $stock = Supply::amounts($project->id, $codes);
        // Everything is counted by building here. What is meant for nobody in particular stands under 0, and that is all of it where no building has to share.
        $here = $asked = $same = $open = [];
        foreach ($needs as $need) {
            $open[$heaps[$need->row->ref()]][$need->building()] = true;
        }
        [$shared, $named] = [array_filter($goods, fn (array $good) => $project->shares($good['item'])), null];
        // What a building has asked for is its own as long as a work there needs it. When all these works are over, it is for whoever comes next. But if the schedule has never named it there,
        // or if it was asked for since, nobody knows what that building wants it for.
        $whose = function (string $ref, ?int $site, string $askedAt) use ($project, $shared, $heaps, $open, &$named): int {
            if ($site === null || ! isset($shared[$ref])) {
                return 0;
            }
            if (isset($open[$heaps[$ref]][$site])) {
                return $site;
            }
            if ($named === null) {
                $some = array_values(array_unique(array_intersect_key($heaps, $shared)));
                $named = self::named($project->id, array_intersect($heaps, $some), array_merge(...array_map(fn (string $heap) => array_diff($project->sites->modelKeys(), array_keys($open[$heap] ?? [])), $some)));
            }
            $over = $named[$heaps[$ref]][$site] ?? null;

            return $over === null || $askedAt >= $over ? $site : 0;
        };
        $meant = self::meant($project, array_intersect_key($stock, $shared), $whose);
        foreach ($heaps as $ref => $heap) {
            $same[$heap][] = (string) $ref;
            $here[$heap][0] = ($stock[$ref] ?? new ItemStock)->onHand()->plus($here[$heap][0] ?? 0);
            foreach ($meant[$ref] ?? [] as $site => $quantity) {
                $here[$heap][0] = $here[$heap][0]->minus($quantity);
                $here[$heap][$site] = $quantity->plus($here[$heap][$site] ?? 0);
            }
        }
        foreach (Supply::asking($project->id, $codes) as $row) {
            [$heap, $site] = [$heaps[$ref = Supply::ref($row)], $whose($ref, $row->for_site_id, $row->asked_at)];
            $asked[$heap][$site] = $row->left->plus($asked[$heap][$site] ?? 0);
        }
        // Nobody knows when an order without a day will come. It is taken for one that comes in time, or it would be bought twice.
        $orders = Supply::arriving($project->id, $codes)->filter(fn (object $order) => $order->left->isPositive())->each(fn (object $order) => $order->building = $whose(Supply::ref($order), $order->for_site_id, $order->asked_at))
            ->sortBy(fn (object $order) => [$order->expected_on ?? '', $order->order_id]);
        $orders = self::withoutSurplus($orders)->groupBy(fn (object $order) => $heaps[Supply::ref($order)])->map(fn (Collection $orders) => $orders->values()->all())->all();

        foreach ($needs as $need) {
            [$heap, $site] = [$heaps[$need->row->ref()], $need->building()];
            $need->refs = $same[$heap];
            $need->own = self::take($here[$heap], $site, $need->missing);
            $need->here = $need->own->plus(self::take($here[$heap], 0, $need->missing->minus($need->own)));
            $need->missing = $need->missing->minus($need->here);
        }
        foreach ($needs as $need) {
            $need->spare = $here[$heaps[$need->row->ref()]][$need->building()] ?? $need->spare;
        }
        // First what was asked for by the building of the work, then what nobody has named one for.
        foreach ([true, false] as $isOwn) {
            foreach ($needs as $need) {
                foreach ($orders[$heaps[$need->row->ref()]] ?? [] as $order) {
                    if ($order->building === ($isOwn ? $need->building() : 0)) {
                        $need->await($order);
                    }
                }
            }
        }
        foreach ([true, false] as $isOwn) {
            foreach ($needs as $need) {
                if (isset($asked[$heap = $heaps[$need->row->ref()]])) {
                    $need->asked = $need->asked->plus(self::take($asked[$heap], $isOwn ? $need->building() : 0, $need->missing->minus($need->asked)));
                }
            }
        }
    }

    /**
     * A lorry brings more than a building has asked for. The rest will be free when it comes, see Reserves::arrive(), so it is nobody's before that as well.
     *
     * @param  Collection<int, object>  $orders  see Supply::arriving(), each with the building that it is for, the first to come first
     * @return Collection<int, object>
     */
    private static function withoutSurplus(Collection $orders): Collection
    {
        // Nearly always all that has come and will come is what the request has asked for, and then nobody has to be asked.
        $lines = $orders->where('building', '!=', 0)->groupBy('request_line_id')->filter(fn (Collection $of) => $of->reduce(fn (BigDecimal $sum, object $order) => $sum->plus($order->left), decimal($of[0]->brought))
            ->plus(decimal($of[0]->stock_quantity ?? 0))->isGreaterThan(decimal($of[0]->wanted)));
        $lacks = $lines->isEmpty() ? [] : array_map(fn (object $line) => BigDecimal::max($line->wanted->minus($line->has)->minus($line->free), 0), Reserves::had($lines->keys()->all()));

        return $orders->flatMap(function (object $order) use (&$lacks) {
            if ($order->building === 0 || ! isset($lacks[$line = $order->request_line_id])) {
                return [$order];
            }
            [$own, $rest] = [BigDecimal::min($order->left, $lacks[$line]), clone $order];
            [$rest->left, $rest->building, $order->left, $lacks[$line]] = [$order->left->minus($own), 0, $own, $lacks[$line]->minus($own)];

            return array_filter([$order, $rest], fn (object $some) => $some->left->isPositive());
        })->values();
    }

    /**
     * In which of these buildings the schedule names these materials, and since when nothing is to be done there with them any more. Only for buildings where no work needs them now.
     * A work that has left the schedule since counts as well. What nobody has approved yet does not.
     *
     * @param  array<string, string>  $heaps  see heaps(), only what matters
     * @param  array<int>  $sites
     * @return array<string, array<int, string>> by heap and building: the moment when somebody has decided that such a work is over, or when its last report was approved. A report that is approved later
     *                                          tells of the end of its day all the same: by then something may have been asked for what comes next
     */
    public static function named(int $projectId, array $heaps, array $sites): array
    {
        // A correction is approved much later, but it tells of the same day.
        $first = fn (string $column) => DB::raw("max(case when corrects_id is null then {$column} end) as {$column}");
        $rows = Supply::only(DB::table('schedule_materials')->join('schedule_tasks', 'schedule_tasks.id', '=', 'schedule_materials.task_id')->join('estimate_lines', 'estimate_lines.id', '=', 'schedule_tasks.estimate_line_id'), 'schedule_materials', array_map(strval(...), array_keys($heaps)))
            ->where(aside('schedule_tasks.project_id'), $projectId)->whereNotNull('schedule_tasks.quantity')->whereIntegerInRaw(aside('estimate_lines.site_id'), array_unique($sites))
            ->leftJoin('report_works', 'report_works.estimate_line_id', '=', 'schedule_tasks.estimate_line_id')->leftJoin('daily_reports', fn (JoinClause $join) => $join->on('daily_reports.id', '=', 'report_works.report_id')->where('daily_reports.status', 'approved'))
            ->groupBy('schedule_materials.estimate_line_id', 'schedule_materials.extra_material_id', 'estimate_lines.site_id')
            ->get(['schedule_materials.estimate_line_id', 'schedule_materials.extra_material_id', 'estimate_lines.site_id', DB::raw('max(over_at) as over_at'), $first('approved_at'), $first('work_date'), DB::raw('max(work_date) as last_day')]);
        $named = [];
        foreach ($rows as $row) {
            [$heap, $worked] = [$heaps[Supply::ref($row)], $row->last_day === null ? '' : day_after($row->last_day)];
            $named[$heap][$row->site_id] = max($named[$heap][$row->site_id] ?? '', $row->over_at ?? '', $row->work_date === $row->last_day ? min($worked, $row->approved_at ?? '') : $worked);
        }

        return $named;
    }

    /**
     * What of the general material on hand is meant for which building: kept for it in the store, or handed out for it and not used yet.
     *
     * @param  array<string, ItemStock>  $stock  by position, only what several buildings share
     * @param  callable(string, ?int, string): int  $whose  0 if what was asked for a building at this moment is not meant for it any more
     * @return array<string, array<int, BigDecimal>> by position and building
     */
    private static function meant(Project $project, array $stock, callable $whose): array
    {
        [$kept, $handed] = [Kept::of($project->id, $stock), Handed::of($project->id, array_filter($stock, fn (ItemStock $item) => $item->at('site')->isPositive()))];
        $meant = $late = [];
        foreach (array_keys($stock) as $ref) {
            foreach ($project->sites as $site) {
                $meant[$ref][$site->id] = $kept[$ref]->aside($site->id)->plus(($handed[$ref] ?? null)?->held($site->id) ?? 0);
                if (! $claims = $kept[$ref]->claims($site->id)) {
                    continue;
                }
                if ($whose((string) $ref, $site->id, '') !== 0) {
                    $meant[$ref][$site->id] = $meant[$ref][$site->id]->plus($kept[$ref]->claimed($site->id));
                } else {
                    // Its works are over, so it matters when each of them was asked for.
                    $late[] = [$ref, $site->id, $claims];
                }
            }
        }
        $askedAt = $late ? DB::table('material_request_lines')->join('material_requests', 'material_requests.id', '=', 'request_id')->whereIntegerInRaw('material_request_lines.id', array_merge(...array_map(fn (array $some) => array_keys($some[2]), $late)))->pluck('sent_at', 'material_request_lines.id') : [];
        foreach ($late as [$ref, $site, $claims]) {
            foreach ($claims as $line => $quantity) {
                $meant[$ref][$site] = $meant[$ref][$site]->plus($whose((string) $ref, $site, $askedAt[$line]) === 0 ? 0 : $quantity);
            }
        }

        return array_map(fn (array $sites) => array_filter($sites, fn (BigDecimal $sum) => $sum->isPositive()), $meant);
    }

    /**
     * As much as is lacking, if there is so much.
     *
     * @param  array<int, BigDecimal>  $parts  by building
     */
    private static function take(array &$parts, int $site, BigDecimal $lacks): BigDecimal
    {
        $some = BigDecimal::min($lacks, BigDecimal::max($parts[$site] ?? 0, 0));
        if ($some->isPositive()) {
            $parts[$site] = $parts[$site]->minus($some);
        }

        return $some;
    }

    /**
     * What was poured is not needed any more, although no report has counted the work yet. A report that waits for the manager says already whose it was, and the rest was for the work that begins first.
     *
     * @param  Collection<int, self>  $needs
     * @param  array<string, string>  $heaps  see heaps()
     * @param  array<string, array<int, BigDecimal>>  $had  by heap and building, see Poured
     * @return Collection<int, self> those that still need something
     */
    private static function withoutPoured(Schedule $schedule, Collection $needs, array $heaps, array $had): Collection
    {
        if ($had === []) {
            return $needs;
        }
        // With such a report a work may be over. Nobody buys anything for it any more, but what was poured for it is not there for the next one.
        $over = $schedule->works->filter(fn (PlannedWork $work) => ! $work->isOpen() && $work->waiting->isPositive());
        $rows = $over->isEmpty() ? [] : ScheduleMaterial::whereIntegerInRaw('task_id', $over->keys())->tap(fn (Builder $query) => Supply::only($query->getQuery(), 'schedule_materials', array_map(strval(...), array_keys($heaps))))->get();
        $all = $needs->concat(collect($rows)->map(fn (ScheduleMaterial $row) => new self($row->setRelation('task', $over[$row->task_id]->task), $over[$row->task_id])))
            ->sortBy(fn (self $need) => [$need->work->task->line->site->isGeneral(), $need->turn]);
        $serve = function (self $need, BigDecimal $rest, array $sites) use (&$had, $heaps): void {
            foreach ($sites as $site) {
                $part = BigDecimal::min($rest, $need->needed, $had[$heap = $heaps[$need->row->ref()]][$site] ?? 0);
                if ($part->isPositive()) {
                    [$rest, $had[$heap][$site]] = [$rest->minus($part), $had[$heap][$site]->minus($part)];
                    $need->needed = $need->missing = $need->needed->minus($part);
                }
            }
        };
        [$told, $shares] = [Poured::told($schedule->project, $all->filter(fn (self $need) => $need->work->waiting->isPositive())->map(fn (self $need) => $need->work->task)), []];
        // Works that share a line share what its reports say as well.
        $share = function (PlannedWork $work) use (&$told): array {
            [$line, $mine, $parts] = [$work->task->estimate_line_id, $work->waiting, []];
            foreach ($told[$line] ?? [] as $index => [$volume, $sites]) {
                $some = BigDecimal::min($mine, $volume);
                [$mine, $told[$line][$index][0], $parts[]] = [$mine->minus($some), $volume->minus($some), [$some, $sites]];
            }

            return $parts;
        };
        foreach ($all as $need) {
            foreach ($shares[$need->work->task->id] ??= $share($need->work) as [$volume, $sites]) {
                $serve($need, $need->row->neededFor($volume), $sites);
            }
        }
        foreach ($all->filter(fn (self $need) => $need->work->isOpen()) as $need) {
            // The rest was poured for what nobody has reported yet. A work of the general area is done in all the buildings, and any of their reports may count it. So it has had what their own works did not need.
            [$work, $site] = [$need->work, $need->work->task->line->site];
            $serve($need, $need->row->neededFor(BigDecimal::max($work->quantity->minus($work->done)->minus($work->waiting), 0)), $site->isGeneral() ? array_keys($had[$heaps[$need->row->ref()]] ?? []) : [$site->id]);
        }

        return $needs->filter(fn (self $need) => $need->needed->isPositive())->values();
    }

    /** Takes what it lacks from an order. */
    private function await(object $order): void
    {
        $part = BigDecimal::min($this->missing, $order->left);
        if (! $part->isPositive()) {
            return;
        }
        [$order->left, $this->missing, $this->orders[$order->order_id]] = [$order->left->minus($part), $this->missing->minus($part), $order->expected_on];
        $isInTime = $order->expected_on === null || $order->expected_on >= today()->format('Y-m-d') && $order->expected_on <= $this->arriveBy()->format('Y-m-d');
        if ($isInTime) {
            $this->coming = $this->coming->plus($part);
        } else {
            [$this->delayed, $this->late[$order->order_id]] = [$this->delayed->plus($part), $part->plus($this->late[$order->order_id] ?? 0)];
        }
    }

    public function item(): EstimateLine|ExtraMaterial
    {
        return $this->row->item();
    }

    /** Whose work it is. For the works of the general area that is this area itself. */
    public function building(): int
    {
        return $this->work->task->line->site_id;
    }

    /** The last day for a supplier to bring it: it has to be accepted before the work begins. */
    public function arriveBy(): Carbon
    {
        return Workdays::day($this->day - $this->row->acceptance_days);
    }

    public function neededOn(): Carbon
    {
        return Workdays::day($this->day);
    }

    public function buyBy(): Carbon
    {
        return Workdays::day($this->buyBy);
    }

    /** The last day for the customer to agree to it. */
    public function decideBy(): Carbon
    {
        return Workdays::day($this->day - $this->row->lead() + $this->row->approval_days);
    }

    /** The customer has to agree to it before it is bought, and has not. */
    public function lacksApproval(): bool
    {
        return ! in_array($this->approval, ['free', 'approved'], true);
    }

    public function state(): string
    {
        return match (true) {
            $this->missing->isPositive() => $this->buyBy()->isBefore(today()) ? 'missed' : 'short',
            $this->delayed->isPositive() => 'delayed',
            $this->coming->isPositive() => 'coming',
            default => 'ready',
        };
    }

    /** The class of its mark on a page. */
    public function tone(): string
    {
        return ['ready' => 'active', 'coming' => 'active', 'delayed' => 'loss', 'short' => 'preparing', 'missed' => 'loss'][$this->state()];
    }

    /** The form of a request that has all this in it already. */
    public function askUrl(Project $project): string
    {
        return route('requests.create', [$project->id, 'qrafik' => $this->row->id, 'movqe' => $this->row->ref()]);
    }

    /** Nobody has said how long the delivery takes. Then it has to be bought earlier than the last day says. */
    public function lacksTerm(): bool
    {
        return $this->row->delivery_days === null;
    }

    /** The customer is waited for, and nobody has said for how many days. */
    public function lacksAnswerDays(): bool
    {
        return $this->lacksApproval() && $this->row->approval_days === 0;
    }

    /** The supplier should have brought it already. */
    public function isOverdue(): bool
    {
        return collect($this->orders)->contains(fn (?string $day) => $day !== null && $day < today()->format('Y-m-d'));
    }

    /** What will not be there when the work begins: nobody has ordered it, or it comes too late. */
    public function lacks(): BigDecimal
    {
        return $this->missing->plus($this->delayed);
    }

    /** What nobody has asked for yet. */
    public function toAsk(): BigDecimal
    {
        return $this->missing->minus($this->asked);
    }
}
