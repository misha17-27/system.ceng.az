<?php

namespace App\Support\Supply;

use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\MaterialRequest;
use App\Models\Project;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Support\Drawing\DrawingCheck;
use App\Support\Drawing\Gap;
use App\Support\Drawing\Shares;
use App\Support\Exact;
use App\Support\Money\Coverage;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Reads balances, orders and requests. */
class Supply
{
    public static function ref(object $row): string
    {
        return $row->estimate_line_id !== null ? (string) $row->estimate_line_id : 'e'.$row->extra_material_id;
    }

    /** @param ?array<string> $refs null for the whole project */
    public static function only(Builder $query, string $table, ?array $refs): Builder
    {
        if ($refs === null) {
            return $query;
        }
        [$lines, $extras] = [[], []];
        foreach ($refs as $ref) {
            str_starts_with($ref, 'e') ? $extras[] = (int) substr($ref, 1) : $lines[] = (int) $ref;
        }

        // An empty list is left out: SQLite would not use the index of the other one.
        return $query->where(fn (Builder $query) => $query
            ->when($lines || ! $extras, fn (Builder $query) => $query->whereIntegerInRaw("{$table}.estimate_line_id", $lines))
            ->when($extras, fn (Builder $query) => $query->orWhereIntegerInRaw("{$table}.extra_material_id", $extras)));
    }

    /** How much one movement has added to what lies there, at whatever place, and what it has used up or written off. A reverse movement goes the other way round, so it takes its own quantity back everywhere. */
    public const HAND = 'case when to_place is not null and from_place is null then quantity when from_place is not null and to_place is null then -quantity else 0 end';

    public const USED = "case when kind <> 'use' then 0 when from_place is null then -quantity else quantity end";

    public const LOST = "case when kind <> 'write_off' then 0 when from_place is null then -quantity else quantity end";

    /**
     * Movements of one project, or of positions in several. Some positions are found by their own numbers, see aside().
     *
     * @param  int|array<int>  $projectIds
     * @param  ?array<string>  $refs  null for the whole project
     */
    private static function movements(int|array $projectIds, ?array $refs): Builder
    {
        return self::only(self::in(DB::table('stock_movements'), aside('stock_movements.project_id', $refs !== null), $projectIds), 'stock_movements', $refs);
    }

    /** @param int|array<int> $projectIds one or several */
    private static function in(Builder $query, Expression|string $project, int|array $projectIds): Builder
    {
        return is_array($projectIds) ? $query->whereIn($project, $projectIds) : $query->where($project, $projectIds);
    }

    /**
     * How much of every position is there and how much was used up. What it has cost takes longer to find out, see stock().
     *
     * @param  int|array<int>  $projectIds
     * @param  ?array<string>  $refs  null for the whole project
     * @return array<string, ItemStock> by position
     */
    public static function amounts(int|array $projectIds, ?array $refs = null): array
    {
        // A position belongs to one project only.
        return array_reduce(self::counted((array) $projectIds, $refs), fn (array $all, array $items) => $all + $items, []);
    }

    /** @return array<int, array<string, ItemStock>> by project and position, every project in it */
    private static function counted(array $projectIds, ?array $refs): array
    {
        $at = fn (string $place) => Exact::sum("case when to_place = '{$place}' then quantity when from_place = '{$place}' then -quantity else 0 end", $place);
        // Whether anything has ever come from another building. Only then its price has to be looked for there, see stocks().
        $came = Exact::sum("case when kind = 'transfer' and from_place is null then quantity else 0 end", 'came');
        // For a whole project one index has all this and has it in this order, see the last migration of stock_movements.
        [$items, $of] = [array_fill_keys($projectIds, []), ['project_id', 'estimate_line_id', 'extra_material_id', 'owner']];
        foreach (self::movements($projectIds, $refs)->groupBy($of)->get([...$of, $at('stock'), $at('site'), Exact::sum(self::USED, 'used'), Exact::sum(self::LOST, 'lost'), $came]) as $row) {
            ($items[$row->project_id][self::ref($row)] ??= new ItemStock)->count($row);
        }

        return $items;
    }

    /**
     * @param  int|array<int>  $projectId  one, or several at once
     * @param  ?array<string>  $refs  null for the whole project
     * @return array<string, ItemStock> by position, with what the company has paid for it
     */
    public static function stock(int|array $projectId, ?array $refs = null): array
    {
        return array_reduce(self::stocks((array) $projectId, $refs), fn (array $all, array $items) => $all + $items, []);
    }

    /**
     * The same of all projects of a page at once, each of them apart.
     *
     * @param  ?array<string>  $refs  null for whole projects
     * @return array<int, array<string, ItemStock>> by project and position, every project in it
     */
    public static function stocks(array $projectIds, ?array $refs = null): array
    {
        $items = self::counted($projectIds, $refs);
        if (array_filter($items) === []) {
            return $items;
        }
        $moved = array_keys(array_filter($items, fn (array $some) => array_filter($some, fn (ItemStock $item) => $item->hasCome()) !== []));
        $sources = $moved ? self::sourcesOf($moved) : [];
        $asked = array_map(array_keys(...), $items);
        if ($refs !== null) {
            foreach ($sources as $from) {
                $refs = [...$refs, ...array_merge([], ...array_map(fn ($ref) => array_keys(self::upstream((string) $ref, $from)), $refs))];
            }
            $refs = array_values(array_unique(array_map(strval(...), $refs)));
        }
        // An invoice counts before the order. Nearly always both say the same, and then the database adds all of it up. The other positions are gone through receipt by receipt.
        $apart = array_map(array_flip(...), Coverage::repriced($projectIds, $refs));
        $rows = self::movements($projectIds, $refs)->leftJoin('receipt_lines', 'receipt_lines.id', '=', 'stock_movements.receipt_line_id')
            ->where('owner', 'company')->whereIn('kind', ['receipt', 'supplier_return'])
            // The plus sign as in aside(): here it is the kind of movement that leads to few rows.
            ->groupByRaw('stock_movements.project_id, +stock_movements.estimate_line_id, stock_movements.extra_material_id, to_place, receipt_lines.price')
            ->get([
                'stock_movements.project_id', DB::raw('+stock_movements.estimate_line_id as estimate_line_id'), 'stock_movements.extra_material_id', 'to_place', 'receipt_lines.price',
                Exact::sum('stock_movements.quantity', 'quantity'), Exact::money('stock_movements.quantity', 'receipt_lines.price', 'money'),
            ]);
        foreach ($rows as $row) {
            if (! isset($apart[$row->project_id][$ref = self::ref($row)])) {
                // Something new may have arrived between the two questions.
                ($items[$row->project_id][$ref] ??= new ItemStock)->buy($row);
            }
        }
        foreach ($apart ? Coverage::goods(array_keys($apart), array_map(strval(...), array_merge(...array_map(array_keys(...), array_values($apart))))) : [] as $project => $positions) {
            foreach ($positions as $ref => $goods) {
                foreach ($goods as $row) {
                    // Not before there is something: an invoice alone does not bring a position into the stock.
                    ($items[$project][$ref] ??= new ItemStock)->buy($row);
                }
            }
        }
        foreach ($sources as $project => $from) {
            self::price($items[$project], $from);
        }

        return $refs === null || $sources === [] ? $items : array_map(fn (int $project) => array_intersect_key($items[$project], array_flip($asked[$project])), array_combine($projectIds, $projectIds));
    }

    /** @return array<string, array<string, BigDecimal>> how much came to a position, by position and by where it came from. There and back is one difference */
    public static function sources(int $projectId): array
    {
        return self::sourcesOf([$projectId])[$projectId];
    }

    /**
     * The same of all projects of a page at once.
     *
     * @param  list<int>  $projectIds
     * @return array<int, array<string, array<string, BigDecimal>>> by project, of every one of them
     */
    public static function sourcesOf(array $projectIds): array
    {
        $net = array_fill_keys($projectIds, []);
        $of = ['project_id', 'estimate_line_id', 'extra_material_id', 'to_line_id', 'to_extra_id'];
        foreach (DB::table('transfers')->whereIntegerInRaw('project_id', $projectIds)->where('status', 'confirmed')->where('owner', 'company')->groupBy($of)->get([...$of, Exact::sum('quantity', 'quantity')]) as $row) {
            [$in, $from, $to] = [$row->project_id, self::ref($row), $row->to_line_id !== null ? (string) $row->to_line_id : 'e'.$row->to_extra_id];
            $net[$in][$to][$from] = decimal($row->quantity)->plus($net[$in][$to][$from] ?? 0);
            $net[$in][$from][$to] = BigDecimal::zero()->minus(decimal($row->quantity))->plus($net[$in][$from][$to] ?? 0);
        }

        return array_map(fn (array $project) => array_map(fn (array $from) => array_filter($from, fn (BigDecimal $quantity) => $quantity->isPositive()), $project), $net);
    }

    /** @return array<string, true> every position from which something in this one has come, however long the way was */
    private static function upstream(string $ref, array $sources): array
    {
        [$found, $next] = [[], array_keys($sources[$ref] ?? [])];
        while (($one = array_pop($next)) !== null) {
            if (! isset($found[$one])) {
                $found[$one] = true;
                array_push($next, ...array_keys($sources[$one] ?? []));
            }
        }

        return $found;
    }

    /**
     * What came from another building costs what it costs there today: an invoice, a return or a cancelled receipt there counts here at once, and nothing is written down that could become wrong.
     * Positions between which material went round in a circle are one heap with one average.
     *
     * @param  array<string, ItemStock>  $items
     */
    private static function price(array $items, array $sources): void
    {
        $upstream = $known = [];
        foreach (array_keys($sources) as $ref) {
            $upstream[$ref] = self::upstream((string) $ref, $sources);
        }
        $of = function (string $ref) use (&$of, &$known, $items, $sources, $upstream): array {
            if (isset($known[$ref])) {
                return $known[$ref];
            }
            $heap = array_filter(array_map(strval(...), array_keys($upstream[$ref] ?? [])), fn (string $one) => isset($upstream[$one][$ref])) ?: [$ref];
            [$priced, $cost, $unpriced] = [BigDecimal::zero(), BigDecimal::zero(), BigDecimal::zero()];
            foreach ($heap as $one) {
                [$p, $c, $u] = ($items[$one] ?? new ItemStock)->own();
                [$priced, $cost, $unpriced] = [$priced->plus($p), $cost->plus($c), $unpriced->plus($u)];
                foreach (array_diff_key($sources[$one] ?? [], array_flip($heap)) as $from => $quantity) {
                    [$p, $c, $u] = $of((string) $from);
                    if ($p->isPositive()) {
                        // Not rounded to a qəpik: it is multiplied by the quantity again.
                        $cost = $cost->plus($c->multipliedBy($quantity)->dividedBy($p, 10, RoundingMode::HalfUp));
                        $priced = $priced->plus($quantity);
                    }
                    if (! $p->isPositive() || $u->isPositive()) {
                        $unpriced = $unpriced->plus($quantity);
                    }
                }
            }
            foreach ($heap as $one) {
                $known[$one] = [$priced, $cost, $unpriced];
            }

            return $known[$ref];
        };
        foreach ($items as $ref => $item) {
            $item->costs($of((string) $ref));
        }
    }

    public static function stockOf(EstimateLine|ExtraMaterial $item, int $projectId): ItemStock
    {
        return self::stock($projectId, [$item->ref()])[$item->ref()] ?? new ItemStock;
    }

    /** @return array<int, BigDecimal> received by order line, without the receipts that were turned back */
    public static function received(array $orderLineIds): array
    {
        return self::come()->whereIntegerInRaw('receipt_lines.order_line_id', $orderLineIds)
            ->groupBy('receipt_lines.order_line_id')->get(['receipt_lines.order_line_id', Exact::sum('stock_movements.quantity', 'quantity')])
            ->mapWithKeys(fn (object $row) => [$row->order_line_id => decimal($row->quantity)])->all();
    }

    private static function come(): Builder
    {
        return DB::table('receipt_lines')
            ->join('stock_movements', 'stock_movements.receipt_line_id', '=', 'receipt_lines.id')
            ->where('stock_movements.kind', 'receipt')->whereNull('stock_movements.reverses_id')
            ->whereNotExists(fn (Builder $query) => $query->from('stock_movements as back')->whereColumn('back.reverses_id', 'stock_movements.id'));
    }

    /**
     * What orders cover of every request line. A supplier may bring more than was ordered: the surplus counts too,
     * or it would be bought once more. Of a cancelled order only what has arrived counts, and what another building has used up the moment it came does not count: it is still to be bought.
     *
     * @param  bool  $withSurplus  false: what the orders say
     * @return array<int, BigDecimal>
     */
    public static function ordered(array $requestLineIds, bool $withDrafts, ?int $exceptOrder = null, bool $withSurplus = true): array
    {
        $rows = DB::table('purchase_order_lines')->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_lines.order_id')->join('material_request_lines', 'material_request_lines.id', '=', 'purchase_order_lines.request_line_id')
            ->whereIntegerInRaw('request_line_id', $requestLineIds)
            ->when(! $withDrafts, fn (Builder $query) => $query->where('purchase_orders.status', '!=', 'draft'))
            ->when($exceptOrder, fn (Builder $query) => $query->where('order_id', '!=', $exceptOrder))
            ->select('request_line_id', 'purchase_order_lines.quantity', 'purchase_orders.status')
            // Asked in one go: the panel needs this of every project on the page.
            ->selectSub(self::come()->whereColumn('receipt_lines.order_line_id', 'purchase_order_lines.id')->select(Exact::sum('stock_movements.quantity', 'quantity')), 'came')
            ->selectSub(DirectUse::ofOthers()->whereColumn('receipt_lines.order_line_id', 'purchase_order_lines.id')->select(Exact::sum('receipt_uses.quantity', 'quantity')), 'elsewhere')->get();
        $sums = [];
        foreach ($rows as $row) {
            $came = decimal($row->came);
            $quantity = $row->status === 'cancelled' ? $came : BigDecimal::max(decimal($row->quantity), $withSurplus ? $came : 0);
            $sums[$row->request_line_id] = ($sums[$row->request_line_id] ?? BigDecimal::zero())->plus($quantity)->minus($withSurplus ? decimal($row->elsewhere) : 0);
        }

        return $sums;
    }

    /**
     * What the company has had from its suppliers, without what went back to them. What another building has given counts where it is now.
     *
     * @param  int|array<int>  $projectIds
     * @param  string  $owner  "customer": the same of what the customer has brought
     * @return array<string, BigDecimal> by position
     */
    public static function bought(int|array $projectIds, array $refs, string $owner = 'company'): array
    {
        return self::movements($projectIds, $refs)->where('owner', $owner)->whereIn('kind', ['receipt', 'supplier_return', 'transfer'])->groupBy('estimate_line_id', 'extra_material_id')
            ->get(['estimate_line_id', 'extra_material_id', Exact::sum('case when to_place is null then -quantity else quantity end', 'quantity')])
            ->mapWithKeys(fn (object $row) => [self::ref($row) => decimal($row->quantity)])->all();
    }

    /** @return array<string, BigDecimal> ordered and not yet received, by position */
    public static function onWay(int $projectId, array $refs): array
    {
        return self::leftover(self::arriving($projectId, $refs), fn (object $row) => $row->left);
    }

    /**
     * What the suppliers still have to bring, line by line.
     *
     * @param  int|array<int>  $projectIds
     * @param  ?array<string>  $refs  null for the whole project
     * @return Collection<int, object{id: int, order_id: int, supplier_id: int, supplier: string, expected_on: ?string, estimate_line_id: ?int, extra_material_id: ?int, for_site_id: ?int, price: int|float|string|null, approval_id: ?int, left: BigDecimal}>
     */
    public static function arriving(int|array $projectIds, ?array $refs): Collection
    {
        $query = self::in(DB::table('purchase_order_lines'), aside('purchase_orders.project_id', $refs !== null), $projectIds)
            ->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_lines.order_id')->join('suppliers', 'suppliers.id', '=', 'purchase_orders.supplier_id')
            ->join('material_request_lines', 'material_request_lines.id', '=', 'purchase_order_lines.request_line_id')->join('material_requests', 'material_requests.id', '=', 'material_request_lines.request_id')
            ->whereIn('purchase_orders.status', PurchaseOrder::OPEN)
            ->select('purchase_order_lines.id', 'purchase_order_lines.quantity', 'purchase_order_lines.price', 'purchase_order_lines.approval_id', 'estimate_line_id', 'extra_material_id', 'material_request_lines.for_site_id', 'order_id', 'supplier_id', 'suppliers.name as supplier', 'expected_on', 'request_line_id', 'material_request_lines.quantity as wanted', 'stock_quantity', 'material_requests.sent_at as asked_at')
            // Asked in one go, as in ordered().
            ->selectSub(self::come()->whereColumn('receipt_lines.order_line_id', 'purchase_order_lines.id')->select(Exact::sum('stock_movements.quantity', 'quantity')), 'came')
            // With all the other orders for the same request.
            ->selectSub(self::come()->join('purchase_order_lines as every', 'every.id', '=', 'receipt_lines.order_line_id')->whereColumn('every.request_line_id', 'purchase_order_lines.request_line_id')->select(Exact::sum('stock_movements.quantity', 'quantity')), 'brought');

        return self::only($query, 'material_request_lines', $refs)->get()->each(function (object $row) {
            $row->left = decimal($row->quantity)->minus(decimal($row->came));
            $row->expected_on = $row->expected_on === null ? null : substr($row->expected_on, 0, 10);
        });
    }

    /**
     * The same as the orders that bring it: the nearest day first, and those without a day last. An order may have a material in several lines, and it comes in one go all the same.
     *
     * @param  Collection<int, object>  $rows  see arriving()
     * @return array<string, list<object{order_id: int, supplier: string, expected_on: ?string, left: BigDecimal}>> by position
     */
    private static function orders(Collection $rows): array
    {
        return $rows->filter(fn (object $row) => $row->left->isPositive())->groupBy(self::ref(...))->map(fn (Collection $rows) => $rows->groupBy('order_id')
            ->map(fn (Collection $lines) => (object) ['order_id' => $lines[0]->order_id, 'supplier' => $lines[0]->supplier, 'expected_on' => $lines[0]->expected_on, 'left' => BigDecimal::sum(...$lines->pluck('left'))])
            ->sortBy(fn (object $order) => [$order->expected_on ?? '9999', $order->order_id])->values()->all())->all();
    }

    /**
     * Everything that the requests ask for, whatever has become of it since. A draft asks nobody for anything yet.
     *
     * @param  int|array<int>  $projectIds
     * @return array<string, BigDecimal> by position
     */
    public static function asked(int|array $projectIds, array $refs): array
    {
        $query = self::in(DB::table('material_request_lines'), aside('material_requests.project_id'), $projectIds)->join('material_requests', 'material_requests.id', '=', 'material_request_lines.request_id')
            ->whereNotIn('material_requests.status', ['draft', 'cancelled'])->where('material_request_lines.status', '!=', 'cancelled')->groupBy('estimate_line_id', 'extra_material_id');

        return self::only($query, 'material_request_lines', $refs)->get(['estimate_line_id', 'extra_material_id', Exact::sum('quantity', 'quantity')])->mapWithKeys(fn (object $row) => [self::ref($row) => decimal($row->quantity)])->all();
    }

    /** @param int|array<int> $projectIds @return array<string, BigDecimal> asked for and not yet ordered, by position */
    public static function requested(int|array $projectIds, array $refs): array
    {
        return self::leftover(self::asking($projectIds, $refs), fn (object $row) => $row->left);
    }

    /** @param int|array<int> $projectIds @return Collection<int, object{id: int, estimate_line_id: ?int, extra_material_id: ?int, for_site_id: ?int, left: BigDecimal}> the same line by line, never below zero */
    public static function asking(int|array $projectIds, array $refs): Collection
    {
        $query = self::in(DB::table('material_request_lines'), aside('material_requests.project_id'), $projectIds)
            ->join('material_requests', 'material_requests.id', '=', 'material_request_lines.request_id')
            ->whereIn('material_requests.status', MaterialRequest::OPEN)
            ->where('material_request_lines.status', '!=', 'cancelled')
            ->select('material_request_lines.id', 'quantity', 'stock_quantity', 'estimate_line_id', 'extra_material_id', 'for_site_id', 'sent_at as asked_at');
        $rows = self::only($query, 'material_request_lines', $refs)->get();
        $ordered = self::ordered($rows->pluck('id')->all(), withDrafts: false);

        return $rows->each(fn (object $row) => $row->left = BigDecimal::max(decimal($row->quantity)->minus(decimal($row->stock_quantity ?? 0))->minus($ordered[$row->id] ?? 0), 0));
    }

    private static function leftover(iterable $rows, callable $left): array
    {
        $sums = [];
        foreach ($rows as $row) {
            $ref = self::ref($row);
            $sums[$ref] = ($sums[$ref] ?? BigDecimal::zero())->plus(BigDecimal::max($left($row), 0));
        }

        return $sums;
    }

    /**
     * @param  iterable<EstimateLine|ExtraMaterial|Gap>  $items  a question of the drawings as well, as long as nobody has given it a code
     * @param  ?DrawingCheck  $check  if the drawings have been compared with the estimate already
     * @param  bool  $isAsked  somebody has asked for them and wants to order them now, see Gap::wasShortage()
     * @return array<string, Need>
     */
    public static function needs(Project $project, iterable $items, ?DrawingCheck $check = null, bool $isAsked = false): array
    {
        return self::counting($project, $items, $check, $isAsked)([]);
    }

    /**
     * The same for whoever has to count again and again: everything is read once.
     *
     * @return Closure(array<string, BigDecimal>): array<string, Need> what is needed if so much more has been ordered, by position
     */
    public static function counting(Project $project, iterable $items, ?DrawingCheck $check = null, bool $isAsked = false): Closure
    {
        $items = collect($items);
        $check ??= DrawingCheck::needed($project, $items);
        $goods = $check?->wanting($items) ?? $items->mapWithKeys(fn (EstimateLine|ExtraMaterial $item) => [$item->ref() => ['item' => $item]])->all();
        $refs = array_keys($goods);
        [$stock, $arriving, $requested] = [self::amounts($project->id, $refs), self::arriving($project->id, $refs), self::requested($project->id, $refs)];
        [$onWay, $orders] = [self::leftover($arriving, fn (object $row) => $row->left), self::orders($arriving)];

        return function (array $more) use ($items, $check, $isAsked, $goods, $stock, $onWay, $orders, $requested): array {
            $alone = [];
            foreach ($goods as $ref => ['item' => $item]) {
                $here = $stock[$ref] ??= new ItemStock;
                $alone[$ref] = new Need($item instanceof EstimateLine ? $item->plan() : null, $here->used(), $here->onHand(), BigDecimal::sum($onWay[$ref] ?? 0, $more[$ref] ?? 0), $requested[$ref] ?? BigDecimal::zero(), orders: $orders[$ref] ?? []);
            }
            $shares = $check ? new Shares($goods, $alone, $stock, $isAsked) : null;

            return $items->mapWithKeys(fn (EstimateLine|ExtraMaterial|Gap $item) => [$ref = $item->ref() => $shares?->need($item) ?? $alone[$ref]])->all();
        };
    }

    /**
     * What is still to be ordered because of a question about the drawings: never more than the question needs, and never more than everything together that the material is there for.
     *
     * @param  EstimateLine|ExtraMaterial|null  $item  under what it is ordered, if it has a code already
     * @param  ?array<string, Need>  $needs  of both, if they are known already
     * @return array{Need, BigDecimal, bool} the figures that decide it, how much it is, and whether they are about more than this question
     */
    public static function lacking(Gap $gap, EstimateLine|ExtraMaterial|null $item, DrawingCheck $check, ?array $needs = null): array
    {
        $needs ??= self::needs($check->project, self::both($gap, $item), $check);
        $own = $needs[($gap->isOutside() ? $gap : $item)->ref()];
        $all = $needs[($item ?? $gap)->ref()];

        return $gap->toOrder($all)->isLessThan($gap->toOrder($own)) ? [$all, $gap->toOrder($all), true] : [$own, $gap->toOrder($own), false];
    }

    /** @return list<EstimateLine|ExtraMaterial|Gap> what the estimate does not have is a question of its own, whatever is ordered because of it */
    private static function both(Gap $gap, EstimateLine|ExtraMaterial|null $item): array
    {
        return array_values(array_filter([$gap->isOutside() ? $gap : null, $item]));
    }

    /**
     * Under which code each of these differences is ordered, and how much of it is still to be ordered.
     *
     * @param  Collection<string, Gap>  $gaps  see Gap::isShortage()
     * @param  User  $user  a draft is known to its author alone
     * @return Collection<string, array{item: EstimateLine|ExtraMaterial|null, isAsked: bool, isOther: bool, need: ?Need, left: BigDecimal, isTogether: bool}>
     */
    public static function shortages(Collection $gaps, DrawingCheck $check, User $user): Collection
    {
        $goods = $gaps->map(fn (Gap $gap) => $gap->isOutside() ? $check->materials($gap) : collect());
        $known = ExtraMaterial::visibleTo($user)->findMany($goods->collapse()->map(fn (ExtraMaterial $material) => $material->id), ['id'])->modelKeys();
        $asked = ExtraMaterial::wanted(withDrafts: true)->findMany($known, ['id'])->modelKeys();
        $isAsked = fn (ExtraMaterial $material) => in_array($material->id, $asked, true);
        $items = $gaps->map(function (Gap $gap, string $ref) use ($goods, $known, $isAsked) {
            [$same, $others] = $goods[$ref]->whereIn('id', $known)->partition(fn (ExtraMaterial $material) => $gap->isIn($material->unit));

            // Asked for already, by whoever it was. What has been cancelled can be asked for once more, and it stays the same material.
            return $gap->isOutside() ? $same->first($isAsked) ?? $others->first($isAsked) ?? $same->first() : $gap->line;
        });
        $needs = $gaps->isEmpty() ? [] : self::needs($check->project, $gaps->flatMap(fn (Gap $gap, string $ref) => self::both($gap, $items[$ref])), $check);

        return $gaps->map(function (Gap $gap, string $ref) use ($items, $isAsked, $needs, $check) {
            $item = $items[$ref];
            // Square metres have been asked for, and now it is rolls: how much of them is there already, only a person can say.
            $isOther = $item !== null && ! $gap->isIn($item->unit);
            [$need, $left, $isTogether] = $isOther ? [null, BigDecimal::zero(), false] : self::lacking($gap, $item, $check, $needs);

            return ['item' => $item, 'isAsked' => $item instanceof ExtraMaterial && $isAsked($item), 'isOther' => $isOther, 'need' => $need, 'left' => $left, 'isTogether' => $isTogether];
        });
    }

    /**
     * What the company provides because of the drawings and nobody has ordered yet.
     *
     * @return Collection<string, BigDecimal> by question
     */
    public static function unasked(DrawingCheck $check, User $user): Collection
    {
        $gaps = $check->project->isTender() || $check->project->isClosed() ? collect() : $check->decided()->filter(fn (Gap $gap) => $gap->isShortage());

        return self::shortages($gaps, $check, $user)->map(fn (array $shortage) => $shortage['left'])->filter(fn (BigDecimal $left) => $left->isPositive());
    }
}
