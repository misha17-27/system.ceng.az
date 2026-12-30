<?php

namespace App\Support\Supply;

use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\MaterialRequestLine;
use App\Models\Project;
use App\Models\Site;
use App\Models\StockMovement;
use App\Models\StockReserve;
use App\Support\Exact;
use App\Support\Notices;
use App\Support\Schedule\Schedule;
use App\Support\Schedule\WorkMaterial;
use Brick\Math\BigDecimal;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Puts material in the store aside and takes it back, always inside Project::exclusively(). What is kept is never more than what is there: whoever takes something out of the store takes it
 * out of what is kept as well. A row that names a movement goes back when this movement is turned back, and with it what a loss has cut off a decision of the buyer, as far as he has not ordered it since.
 */
class Reserves
{
    /**
     * The buildings that general material may be put aside for: those whose works need it first, then the others. What a building has and what it lacks is counted as in the schedule,
     * see WorkMaterial. So what lies for it under another code of the same material is there already, and "beside" says how much that is.
     *
     * @return Collection<int, object{site: Site, needs: Collection<int, WorkMaterial>, first: ?WorkMaterial, needed: BigDecimal, held: BigDecimal, claimed: BigDecimal, beside: BigDecimal, lacks: BigDecimal}>
     */
    public static function queue(Project $project, EstimateLine|ExtraMaterial $item, Kept $kept): Collection
    {
        $needs = Schedule::needsIn($project, collect([$item]))->filter(fn (WorkMaterial $need) => in_array($item->ref(), $need->refs, true))->sortBy(fn (WorkMaterial $need) => $need->turn)->groupBy(fn (WorkMaterial $need) => $need->building());
        $handed = Handed::of($project->id, [$item->ref() => $kept->stock])[$item->ref()];

        return $project->sites->toBase()->map(function (Site $site) use ($needs, $handed, $kept) {
            [$own, $held, $needed, $given] = [$needs->get($site->id, collect()), $handed->held($site->id), BigDecimal::zero(), BigDecimal::zero()];
            foreach ($own as $need) {
                [$needed, $given] = [$needed->plus($need->needed), $given->plus($need->own)];
            }
            $beside = $own->isEmpty() ? $given : $given->plus($own->first()->spare)->minus($held)->minus($kept->forSite($site->id));

            return (object) ['site' => $site, 'needs' => $own, 'first' => $own->first(), 'needed' => $needed, 'held' => $held, 'claimed' => $kept->claimed($site->id), 'beside' => $beside, 'lacks' => $needed->minus($given)];
        })->sortBy(fn (object $row) => [...$row->first->turn ?? [PHP_INT_MAX, 0, 0], $row->site->isGeneral(), $row->site->code])->values();
    }

    /**
     * What would be put aside if the schedule decided: what is free goes to the work that lacks it first. Nobody loses anything by that. It goes by the works and not by the buildings:
     * what one of them needs in the summer must not be put aside for it while another one has nothing for the spring.
     *
     * @param  Collection<int, object>  $queue  see queue()
     * @return array<string, array<int, BigDecimal>> by owner and building, with what is put aside already
     */
    public static function bySchedule(Collection $queue, Kept $kept): array
    {
        $free = $wanted = [];
        foreach (array_keys(StockMovement::OWNERS) as $owner) {
            [$free[$owner], $wanted[$owner]] = [$kept->free($owner), $queue->mapWithKeys(fn (object $row) => [$row->site->id => $kept->aside($row->site->id, $owner)])->all()];
        }
        foreach ($queue->flatMap(fn (object $row) => $row->needs)->sortBy(fn (WorkMaterial $need) => $need->turn) as $need) {
            [$lacks, $site] = [$need->needed->minus($need->own), $need->building()];
            foreach ($free as $owner => $left) {
                $some = BigDecimal::min($lacks, $left);
                [$lacks, $free[$owner], $wanted[$owner][$site]] = [$lacks->minus($some), $left->minus($some), $wanted[$owner][$site]->plus($some)];
            }
        }

        return $wanted;
    }

    /**
     * What people put aside for buildings by hand: the new numbers, all of them at once.
     *
     * @param  array<string, array<int, BigDecimal>>  $wanted  by owner and building
     * @param  callable(Kept): void  $guard  refuses if it is not what the page showed any more
     * @return bool whether anything was written, now or by the first press of the same button
     */
    public function setAside(Project $project, EstimateLine|ExtraMaterial $item, array $wanted, ?string $reason, string $key, callable $guard): bool
    {
        return $project->exclusively(function () use ($project, $item, $wanted, $reason, $key, $guard) {
            if (! $item->refresh()->isApproved()) {
                throw ValidationException::withMessages(['project' => 'Bu material smetada yoxdur. Smeta mühəndisi təsdiq edənə qədər onu ayırmaq olmaz.']);
            }
            [$kept, $changes, $names] = [Kept::ofItem($item, $project->id), [], $project->sites->pluck('name', 'id')];
            foreach ($wanted as $owner => $sites) {
                foreach ($sites as $site => $quantity) {
                    if (! ($change = $quantity->minus($before = $kept->aside($site, $owner)))->isZero()) {
                        $changes[] = [$owner, $site, $change, "{$names[$site]} ".qty($before).' → '.qty($quantity).($owner === 'customer' ? ' (sifarişçinin materialı)' : '')];
                    }
                }
            }
            // Whoever goes back to the form and writes something else into it sends the same key once more, and that is no second press.
            $isKnown = StockReserve::where('form_key', $key)->exists();
            if (! $changes) {
                return $isKnown;
            }
            $guard($kept);
            foreach ($wanted as $owner => $sites) {
                // A building that the form has left out keeps what it has.
                $all = $sites + $names->map(fn (string $name, int $site) => $kept->aside($site, $owner))->all();
                $sum = array_reduce($all, fn (BigDecimal $sum, BigDecimal $one) => $sum->plus($one), BigDecimal::zero());
                $most = $kept->stock->at('stock', $owner)->minus($claimed = $kept->claimed('any', $owner));
                if ($sum->isGreaterThan(BigDecimal::max($most, 0))) {
                    throw ValidationException::withMessages(['kept' => ($owner === 'customer' ? 'Sifarişçinin materialı: anbarda ' : 'Anbarda ').qty($kept->stock->at('stock', $owner))." {$item->unit} var".($claimed->isPositive() ? ', sifarişlər üçün '.qty($claimed).' ayrılıb' : '').'. Binalara cəmi '.qty($most)." {$item->unit} ayırmaq olar, siz ".qty($sum).' yazmısınız.']);
                }
            }
            if ($reason === null && array_filter($changes, fn (array $change) => $change[2]->isNegative())) {
                throw ValidationException::withMessages(['reason' => 'Rezervi azaldırsınız. Səbəbini yazın.']);
            }
            foreach ($changes as $index => [$owner, $site, $change]) {
                $this->put($kept, ['project_id' => $project->id, ...self::position($item), 'owner' => $owner], $site, $change, ['reason' => $reason, 'form_key' => $index === 0 && ! $isKnown ? $key : null]);
            }
            journal("Rezerv dəyişdi: {$item->code()} {$item->name}, ".implode(', ', array_column($changes, 3)).($reason ? ". Səbəb: {$reason}" : ''), $project);
            Project::mustWarn();

            return true;
        }, warns: false);
    }

    private static function position(EstimateLine|ExtraMaterial $item): array
    {
        return ['site_id' => $item->site_id, 'estimate_line_id' => $item instanceof EstimateLine ? $item->id : null, 'extra_material_id' => $item instanceof ExtraMaterial ? $item->id : null];
    }

    /** What still lies in the store for a request is not needed there. The decision of the buyer stands: nothing has to be bought instead. @return ?Kept what is kept after that. Null if nothing lies there for it any more */
    public function letGo(MaterialRequestLine $line, string $reason): ?Kept
    {
        $project = $line->request->project;

        return $project->exclusively(function () use ($project, $line, $reason) {
            [$item, $kept] = [$line->item(), Kept::ofItem($line->item(), $project->id)];
            if (! $left = $kept->claims()[$line->id] ?? null) {
                return null;
            }
            $this->release([$item->ref() => $kept], collect([$line]), $project->id, $reason, 'free');
            journal("Rezerv sərbəst buraxıldı: {$line->request->title()}, {$item->code()} {$item->name}, ".qty($left)." {$item->unit}. Səbəb: {$reason}", $project);
            Notices::handouts($project);
            if ($project->shares($item)) {
                Project::mustWarn();
            }

            return $kept;
        }, warns: false);
    }

    /** Where something handed out comes from. Nobody but the building itself needs its own material; general material is shared as long as there is more than one building. */
    public static function forIssue(bool $isShared, ?int $site): array
    {
        return match (true) {
            ! $isShared => [['claims', 'any'], ['free', null]],
            $site === null => [['claims', null], ['free', null]],
            default => [['claims', $site], ['aside', $site], ['claims', null], ['free', null]],
        };
    }

    /**
     * Where something comes from that is not handed out but leaves the store all the same.
     *
     * @param  array<int, BigDecimal>  $arrived  if its receipt is what goes away: how much was kept for which line of a request because of that, see arrived()
     */
    public static function forLeaving(bool $isShared, array $arrived = []): array
    {
        return [['arrived', $arrived], ['free', null], ...$isShared ? [] : [['cut', 'any']]];
    }

    /** Where goods come from that go back to the supplier. Bad ones that were found on the site are free already, and nobody loses good ones as long as there are others. */
    public static function forSupplier(bool $isShared, array $arrived): array
    {
        return [['free', null], ['arrived', $arrived], ...$isShared ? [] : [['cut', 'any']]];
    }

    /** What is kept for this building, or for the requests without one, is spoilt or lost. */
    public static function forLoss(?int $site): array
    {
        return [...$site === null ? [] : [['aside', $site]], ['cut', $site]];
    }

    /** How much there is in these places. */
    public static function most(Kept $kept, array $places, string $owner): BigDecimal
    {
        $sum = BigDecimal::zero();
        foreach ($places as [$place, $of]) {
            foreach ($kept->in($place, $of, $owner) as $some) {
                $sum = $sum->plus($some);
            }
        }

        return $sum;
    }

    /**
     * Goods leave the store: what was kept of them is kept no more. Called before the balance is counted anew.
     *
     * @param  list<array{string, mixed}>  $places  one after the other
     * @param  ?int  $for  the line of a request that somebody hands it out for. What lies in these places for that one goes first
     * @return list<int> requests that lack something again, see Purchasing::cut()
     */
    public function take(Kept $kept, StockMovement $movement, array $places, ?int $for = null): array
    {
        [$rest, $free, $cut] = [BigDecimal::of($movement->quantity), $kept->free($movement->owner), []];
        $first = $for === null ? [] : array_map(fn (array $place) => [...$place, $for], array_filter($places, fn (array $place) => $place[0] === 'claims'));
        foreach ([...$first, ...$places] as $turn) {
            [$place, $of] = $turn;
            $found = $place === 'free' ? [$free] : $kept->in($place, $of, $movement->owner);
            foreach (isset($turn[2]) ? array_intersect_key($found, [$turn[2] => true]) : $found as $line => $left) {
                $some = BigDecimal::min($rest, $left);
                if (! $some->isPositive()) {
                    continue;
                }
                $rest = $rest->minus($some);
                match ($place) {
                    'free' => null,
                    'aside' => $this->put($kept, $movement, $of, $some->negated(), ['movement_id' => $movement->id]),
                    'cut' => $cut[$line] = $some,
                    default => $this->put($kept, $movement, $kept->siteOf($line), $some->negated(), ['movement_id' => $movement->id, 'request_line_id' => $line, 'is_claim' => true]),
                };
            }
        }

        return $cut ? $this->cut($kept, $movement, $cut) : [];
    }

    /** @param array<int, BigDecimal> $lost by line of a request: it was kept for them, and is there no more. What the buyer wanted to take from the store is to be bought after all, exactly as much as is lost */
    private function cut(Kept $kept, StockMovement $movement, array $lost): array
    {
        $why = mb_substr(implode(': ', array_filter([StockMovement::KINDS[$movement->kind], $movement->reason])), 0, 300);
        $lines = MaterialRequestLine::where('stock_quantity', '>', 0)->findMany(array_keys($lost))->keyBy('id');
        foreach (array_keys($lost) as $id) {
            $of = ['request_line_id' => $id, 'is_claim' => true, 'movement_id' => $movement->id, 'reason' => $why];
            $again = BigDecimal::min($lost[$id], $lines->get($id)->stock_quantity ?? 0);
            $this->put($kept, $movement, $kept->siteOf($id), $again->negated(), [...$of, 'cause' => 'cut']);
            // What had been bought for the request already is not bought once more.
            $this->put($kept, $movement, $kept->siteOf($id), $lost[$id]->minus($again)->negated(), $of);
            if ($line = $lines->get($id)) {
                $line->stock_quantity = (string) BigDecimal::of($line->stock_quantity)->minus($again);
                $line->save();
            }
        }

        return $lines->pluck('request_id')->unique()->values()->all();
    }

    /** One more row. @param StockMovement|array $of whose position and owner it is about */
    private function put(Kept $kept, StockMovement|array $of, ?int $site, BigDecimal $quantity, array $more = []): void
    {
        StockReserve::insert(array_filter([$this->row($kept, $of, $site, $quantity, $more)]));
    }

    /** @return ?array one more row, still to be written. Null if it says nothing */
    private function row(Kept $kept, StockMovement|array $of, ?int $site, BigDecimal $quantity, array $more): ?array
    {
        if ($quantity->isZero()) {
            return null;
        }
        $of = $of instanceof StockMovement ? $of->only(['project_id', 'site_id', 'estimate_line_id', 'extra_material_id', 'owner']) : $of;
        $kept->add($of['owner'], $site, ($more['is_claim'] ?? false) ? $more['request_line_id'] : null, $quantity);

        return [...$of, 'for_site_id' => $site, 'quantity' => (string) $quantity, 'user_id' => auth()->id(), 'created_at' => now(), 'request_line_id' => null, 'is_claim' => false, 'cause' => null, 'reason' => null, ...$more];
    }

    /**
     * Goods are in the store again as if the movement had never been: so is what was kept of them, exactly as much as it had taken. If the buyer's decision does not stand any more,
     * or if he has ordered something else for a part of it since, nobody waits for that part, and it goes where release() would have put it.
     *
     * @param  Collection<int, StockReserve>  $rows  of this movement, see rowsOf()
     * @return array{list<int>, list<int>} requests that have again what was cut off, and those for which something was ordered instead, see Purchasing::mend()
     */
    public function giveBack(Kept $kept, Collection $rows, StockMovement $back): array
    {
        [$cut, $gone, $mended, $late] = [$rows->where('cause', 'cut')->pluck('request_line_id')->unique()->all(), [], [], []];
        $ordered = $cut ? Supply::ordered($cut, withDrafts: true) : [];
        foreach ($rows as $row) {
            [$line, $all, $of] = [$row->requestLine, BigDecimal::of($row->quantity)->negated(), ['movement_id' => $back->id, 'request_line_id' => $row->request_line_id]];
            $some = match (true) {
                ! $row->is_claim => $all,
                ! $line->isDecided() => BigDecimal::zero(),
                $row->cause === 'cut' => BigDecimal::max(BigDecimal::min($all, $line->toBuy()->minus($ordered[$line->id] ?? 0)), 0),
                default => $all,
            };
            $this->put($kept, $back, $row->for_site_id, $some, [...$of, 'is_claim' => $row->is_claim, 'cause' => $row->cause]);
            if ($row->cause === 'cut' && $some->isPositive()) {
                $line->stock_quantity = (string) BigDecimal::of($line->stock_quantity)->plus($some);
                $line->save();
                $mended[] = $line->request_id;
            }
            if ($all->isGreaterThan($some)) {
                $gone[] = [$row, $all->minus($some), $of];
                if ($row->cause === 'cut' && $line->isDecided() && ($ordered[$line->id] ?? null)?->isPositive()) {
                    $late[] = $line->request_id;
                }
            }
        }
        $taken = $gone ? $this->takenAside(collect($gone)->map(fn (array $one) => $one[0]->request_line_id)) : collect();
        foreach ($gone as [$row, $quantity, $of]) {
            if ($part = $taken->get("{$row->request_line_id} {$row->owner}")) {
                $some = BigDecimal::min($quantity, $part->quantity);
                $part->quantity = $part->quantity->minus($some);
                $this->put($kept, $back, $part->for_site_id, $some, $of);
            }
        }

        return [$mended, $late];
    }

    /** @return Collection<string, object{for_site_id: int, quantity: BigDecimal}> what lines of requests have out of the part of their building and have not given back, by line and owner */
    private function takenAside(Collection $lineIds): Collection
    {
        return DB::table('stock_reserves')->whereIntegerInRaw('request_line_id', $lineIds)->where('is_claim', false)->groupBy('request_line_id', 'owner', 'for_site_id')
            ->get(['request_line_id', 'owner', 'for_site_id', Exact::sum('quantity', 'quantity')])->each(fn (object $row) => $row->quantity = decimal($row->quantity)->negated())
            ->keyBy(fn (object $row) => "{$row->request_line_id} {$row->owner}");
    }

    /** @return Collection<int, Collection<int, StockReserve>> by movement */
    public function rowsOf(Collection $movements): Collection
    {
        return StockReserve::with('requestLine')->whereIntegerInRaw('movement_id', $movements->pluck('id'))->orderBy('id')->get()->toBase()->groupBy('movement_id');
    }

    /** The buyer takes this much from the store for a line of a request: first what was put aside for its building, then what is free. */
    public function claim(Kept $kept, MaterialRequestLine $line, int $projectId, BigDecimal $quantity): void
    {
        $site = $line->building();
        [$rest, $taken] = [$quantity, []];
        foreach (['aside', 'free'] as $place) {
            foreach (array_keys(StockMovement::OWNERS) as $owner) {
                $some = BigDecimal::min($rest, match (true) {
                    $place === 'free' => $kept->free($owner)->minus($taken[$owner] ?? 0),
                    $site === null => 0,
                    default => $kept->aside($site, $owner),
                });
                if ($some->isPositive()) {
                    [$rest, $taken[$owner]] = [$rest->minus($some), $some->plus($taken[$owner] ?? 0)];
                    if ($place === 'aside') {
                        $this->put($kept, self::about($line, $projectId, $owner), $site, $some->negated(), ['request_line_id' => $line->id]);
                    }
                }
            }
        }
        foreach ($taken as $owner => $some) {
            $this->put($kept, self::about($line, $projectId, $owner), $site, $some, ['request_line_id' => $line->id, 'is_claim' => true]);
        }
    }

    private static function about(MaterialRequestLine $line, int $projectId, string $owner): array
    {
        return ['project_id' => $projectId, ...$line->only(['site_id', 'estimate_line_id', 'extra_material_id']), 'owner' => $owner];
    }

    /**
     * What is still kept for these lines is not needed for them. What they had out of the part of their building goes back there, the rest is free.
     *
     * @param  array<string, Kept>  $kept  by position
     * @param  Collection<int, MaterialRequestLine>  $lines  of one project
     * @param  ?string  $cause  "free" if the decision of the buyer stands all the same, see letGo()
     */
    public function release(array $kept, Collection $lines, int $projectId, string $reason, ?string $cause = null): void
    {
        [$taken, $rows] = [$this->takenAside($lines->pluck('id')), []];
        foreach ($lines as $line) {
            foreach (array_keys(StockMovement::OWNERS) as $owner) {
                [$part, $of, $more] = [$kept[$line->ref()], self::about($line, $projectId, $owner), ['request_line_id' => $line->id, 'reason' => $reason]];
                $left = $part->claims('any', $owner)[$line->id] ?? BigDecimal::zero();
                $rows[] = $this->row($part, $of, $part->siteOf($line->id), $left->negated(), [...$more, 'is_claim' => true, 'cause' => $cause]);
                if ($row = $taken->get("{$line->id} {$owner}")) {
                    $rows[] = $this->row($part, $of, $row->for_site_id, BigDecimal::min($left, $row->quantity), $more);
                }
            }
        }
        StockReserve::insert(array_filter($rows));
    }

    /**
     * What somebody has let go since the buyer decided. Whoever has asked for it does not get it from there any more.
     *
     * @param  array<int>  $lineIds
     * @return array<int, object{quantity: BigDecimal, reason: string}> by line of a request
     */
    public static function letGoOf(array $lineIds): array
    {
        $gone = [];
        foreach (DB::table('stock_reserves')->whereIntegerInRaw('request_line_id', $lineIds)->where('is_claim', true)->whereNull('movement_id')->orderBy('id')->get(['request_line_id', 'quantity', 'cause', 'reason']) as $row) {
            if ($row->cause === 'free') {
                $gone[$row->request_line_id] = (object) ['quantity' => decimal($row->quantity)->negated()->plus($gone[$row->request_line_id]->quantity ?? 0), 'reason' => $row->reason];
            } elseif (decimal($row->quantity)->isPositive()) {
                // The buyer has decided anew.
                unset($gone[$row->request_line_id]);
            }
        }

        return $gone;
    }

    /** How much of what was kept for this line has been handed out already. */
    public function handedOut(MaterialRequestLine $line): BigDecimal
    {
        return $this->handedOutOf([$line->id])[$line->id] ?? BigDecimal::zero();
    }

    /**
     * @param  array<int>  $lineIds
     * @return array<int, BigDecimal> by line of a request
     */
    public function handedOutOf(array $lineIds): array
    {
        return DB::table('stock_reserves')->join('stock_movements', 'stock_movements.id', '=', 'stock_reserves.movement_id')->whereIntegerInRaw('request_line_id', $lineIds)->where('is_claim', true)->where('stock_movements.kind', 'issue')
            // What was taken back was never handed out, even if nobody waits for it any more.
            ->whereNull('reverses_id')->whereNotExists(fn (Builder $query) => $query->from('stock_movements as back')->whereColumn('back.reverses_id', 'stock_movements.id'))
            ->groupBy('request_line_id')->get(['request_line_id', Exact::sum('stock_reserves.quantity', 'quantity')])->mapWithKeys(fn (object $row) => [$row->request_line_id => decimal($row->quantity)->negated()])->all();
    }

    /**
     * What has come for requests is kept for them, as far as they lacked it. Whatever comes on top of that is free.
     *
     * @param  list<array{StockMovement, MaterialRequestLine, ?int, BigDecimal, BigDecimal}>  $goods  what has come, for which line and which building, how much of it was used up at once, and how much of that in another building
     * @param  array<int, object>  $before  what these lines had until then, see DirectUse::ofRequests()
     */
    public function arrive(array $goods, array $before): void
    {
        [$rows, $came, $kept] = [[], [], $this->keptOnArrival(array_keys($before))];
        foreach ($before as $id => $line) {
            // What was too much beside another receipt is not kept for the line. Now that this other one is cancelled, it still lacks as much.
            $came[$id] = BigDecimal::min($line->came, $line->spent->plus($kept[$id] ?? 0));
        }
        foreach ($goods as [$movement, $line, $site, $used, $elsewhere]) {
            $came[$line->id] = BigDecimal::sum($came[$line->id] ?? 0, $movement->quantity, $elsewhere->negated());
            $lacked = BigDecimal::of($line->quantity)->minus($line->stock_quantity ?? 0)->minus($came[$line->id])->plus($movement->quantity)->minus($used);
            $some = BigDecimal::min(BigDecimal::of($movement->quantity)->minus($used), $lacked);
            if ($some->isPositive() && $line->isDecided()) {
                $rows[] = [
                    ...$movement->only(['project_id', 'site_id', 'estimate_line_id', 'extra_material_id', 'owner']), 'for_site_id' => $site, 'quantity' => (string) $some,
                    'request_line_id' => $line->id, 'is_claim' => true, 'movement_id' => $movement->id, 'user_id' => auth()->id(), 'created_at' => now(),
                ];
            }
        }
        StockReserve::insert($rows);
        $this->trim(collect(array_column($goods, 1))->keyBy('id'));
    }

    /** @return array<int, BigDecimal> how much the receipts that still stand have brought to be kept for these lines of requests */
    private function keptOnArrival(array $lineIds): array
    {
        return DB::table('stock_reserves')->join('stock_movements', 'stock_movements.id', '=', 'stock_reserves.movement_id')->whereIntegerInRaw('request_line_id', $lineIds)->where('is_claim', true)->where('stock_movements.kind', 'receipt')->whereNull('reverses_id')
            ->whereNotExists(fn (Builder $query) => $query->from('stock_movements as back')->whereColumn('back.reverses_id', 'stock_movements.id'))
            ->groupBy('request_line_id')->get(['request_line_id', Exact::sum('stock_reserves.quantity', 'quantity')])->mapWithKeys(fn (object $row) => [$row->request_line_id => decimal($row->quantity)])->all();
    }

    /**
     * Nobody keeps more than was taken from the store or has come for him, and what he has had already counts. Otherwise goods on the site would be kept once more when their receipt
     * is cancelled and written anew, and what comes back from there would be kept although its receipt is gone.
     *
     * @param  Collection<int, MaterialRequestLine>  $lines
     */
    public function trim(Collection $lines): void
    {
        if ($lines->isEmpty()) {
            return;
        }
        $bought = DirectUse::ofRequests($lines->pluck('id')->all());
        $parts = DB::table('stock_reserves')->leftJoin('stock_movements', 'stock_movements.id', '=', 'stock_reserves.movement_id')->whereIntegerInRaw('request_line_id', $lines->pluck('id'))->where('is_claim', true)
            ->groupBy('stock_reserves.project_id', 'request_line_id', 'stock_reserves.owner', 'stock_reserves.for_site_id')->orderBy('stock_reserves.owner')
            ->get(['stock_reserves.project_id', 'request_line_id', 'stock_reserves.owner', 'stock_reserves.for_site_id', Exact::sum('stock_reserves.quantity', 'kept'), Exact::sum("case when kind = 'issue' then -stock_reserves.quantity else 0 end", 'had')])->groupBy('request_line_id');
        $rows = [];
        foreach ($lines as $line) {
            $mine = $parts->get($line->id, collect());
            // What went back to the supplier was not good, wherever it had lain until then.
            $over = $mine->reduce(fn (BigDecimal $sum, object $part) => $sum->plus(decimal($part->kept))->plus(decimal($part->had)), $bought[$line->id]->spent ?? BigDecimal::zero())
                ->minus(BigDecimal::min($line->quantity, BigDecimal::of($line->stock_quantity ?? 0)->plus($bought[$line->id]->came ?? 0)))->minus($bought[$line->id]->back ?? 0);
            foreach ($mine as $part) {
                $some = BigDecimal::min($over, decimal($part->kept));
                if ($some->isPositive()) {
                    $over = $over->minus($some);
                    $rows[] = [
                        ...self::about($line, $part->project_id, $part->owner), 'for_site_id' => $part->for_site_id, 'quantity' => (string) $some->negated(), 'request_line_id' => $line->id, 'is_claim' => true,
                        'reason' => 'Bu sifariş üçün artıq verilib və ya onu gətirən qəbul ləğv edilib', 'user_id' => auth()->id(), 'created_at' => now(),
                    ];
                }
            }
        }
        StockReserve::insert($rows);
    }

    /**
     * What is still kept because of these receipts, or would be if nobody had taken it since.
     *
     * @param  array<int>  $receiptLineIds
     * @return array<int, array<int, BigDecimal>> by line of the receipt and line of the request
     */
    public function arrived(array $receiptLineIds): array
    {
        $rows = DB::table('stock_reserves')->join('stock_movements', 'stock_movements.id', '=', 'stock_reserves.movement_id')->whereIntegerInRaw('stock_movements.receipt_line_id', $receiptLineIds)
            ->where('is_claim', true)->groupBy('stock_movements.receipt_line_id', 'request_line_id')->get(['stock_movements.receipt_line_id', 'request_line_id', DB::raw('sum(stock_reserves.quantity) as quantity')]);
        $found = [];
        foreach ($rows as $row) {
            $found[$row->receipt_line_id][$row->request_line_id] = BigDecimal::max(decimal($row->quantity), 0);
        }

        return $found;
    }
}
