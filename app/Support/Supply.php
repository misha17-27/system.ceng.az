<?php

namespace App\Support;

use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\MaterialRequest;
use App\Models\Project;
use App\Models\PurchaseOrder;
use Brick\Math\BigDecimal;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Reads balances, orders and requests. Sums are made here and not by the database,
 * because SQLite adds decimals up as floats.
 */
class Supply
{
    public static function ref(object $row): string
    {
        return $row->estimate_line_id !== null ? (string) $row->estimate_line_id : 'e'.$row->extra_material_id;
    }

    /** @param ?array<string> $refs null for the whole project */
    private static function only(Builder $query, string $table, ?array $refs): Builder
    {
        if ($refs === null) {
            return $query;
        }
        [$extras, $lines] = collect($refs)->map(fn (int|string $ref) => (string) $ref)->partition(fn (string $ref) => str_starts_with($ref, 'e'));

        return $query->where(fn (Builder $query) => $query
            ->whereIn("{$table}.estimate_line_id", $lines->map(fn (string $ref) => (int) $ref)->all())
            ->orWhereIn("{$table}.extra_material_id", $extras->map(fn (string $ref) => (int) substr($ref, 1))->all()));
    }

    /** @return array<string, ItemStock> by position */
    public static function stock(int $projectId, ?array $refs = null): array
    {
        $query = DB::table('stock_movements')
            ->leftJoin('receipt_lines', 'receipt_lines.id', '=', 'stock_movements.receipt_line_id')
            ->where('stock_movements.project_id', $projectId)
            ->select('stock_movements.estimate_line_id', 'stock_movements.extra_material_id', 'owner', 'kind', 'from_place', 'to_place', 'stock_movements.quantity', 'receipt_lines.price', 'receipt_line_id');
        $items = [];
        $rows = self::only($query, 'stock_movements', $refs)->get();
        // The price in an invoice is not copied to the receipt: once the invoice is cancelled, it is unknown again.
        $prices = $rows->contains(fn (object $row) => $row->receipt_line_id !== null && $row->price === null) ? Coverage::prices($projectId) : [];
        foreach ($rows as $row) {
            $row->price ??= $prices[$row->receipt_line_id ?? 0] ?? null;
            ($items[self::ref($row)] ??= new ItemStock)->add($row);
        }

        return $items;
    }

    public static function stockOf(EstimateLine|ExtraMaterial $item, int $projectId): ItemStock
    {
        return self::stock($projectId, [$item->ref()])[$item->ref()] ?? new ItemStock;
    }

    /** @return array<int, BigDecimal> received by order line, without the receipts that were turned back */
    public static function received(array $orderLineIds): array
    {
        $sums = [];
        $rows = DB::table('receipt_lines')
            ->join('stock_movements', 'stock_movements.receipt_line_id', '=', 'receipt_lines.id')
            ->where('stock_movements.kind', 'receipt')->whereNull('stock_movements.reverses_id')
            ->whereNotExists(fn (Builder $query) => $query->from('stock_movements as back')->whereColumn('back.reverses_id', 'stock_movements.id'))
            ->whereIn('receipt_lines.order_line_id', $orderLineIds)
            ->get(['receipt_lines.order_line_id', 'stock_movements.quantity']);
        foreach ($rows as $row) {
            $sums[$row->order_line_id] = ($sums[$row->order_line_id] ?? BigDecimal::zero())->plus(decimal($row->quantity));
        }

        return $sums;
    }

    /**
     * What orders cover of every request line. A supplier may bring more than was ordered: the surplus counts too,
     * or it would be bought once more. Of a cancelled order only what has arrived counts.
     *
     * @return array<int, BigDecimal>
     */
    public static function ordered(array $requestLineIds, bool $withDrafts, ?int $exceptOrder = null, bool $withSurplus = true): array
    {
        $rows = DB::table('purchase_order_lines')->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_lines.order_id')
            ->whereIn('request_line_id', $requestLineIds)
            ->when(! $withDrafts, fn (Builder $query) => $query->where('status', '!=', 'draft'))
            ->when($exceptOrder, fn (Builder $query) => $query->where('order_id', '!=', $exceptOrder))
            ->get(['purchase_order_lines.id', 'request_line_id', 'quantity', 'status']);
        $received = self::received($rows->pluck('id')->all());
        $sums = [];
        foreach ($rows as $row) {
            $came = $received[$row->id] ?? BigDecimal::zero();
            $quantity = $row->status === 'cancelled' ? $came : BigDecimal::max(decimal($row->quantity), $withSurplus ? $came : 0);
            $sums[$row->request_line_id] = ($sums[$row->request_line_id] ?? BigDecimal::zero())->plus($quantity);
        }

        return $sums;
    }

    /** @return array<string, BigDecimal> ordered and not yet received, by position */
    private static function onWay(int $projectId, array $refs): array
    {
        return self::leftover(self::arriving($projectId, $refs), fn (object $row) => $row->left);
    }

    /**
     * What the suppliers still have to bring, line by line.
     *
     * @param  ?array<string>  $refs  null for the whole project
     * @return Collection<int, object{order_id: int, expected_on: ?string, estimate_line_id: ?int, extra_material_id: ?int, left: BigDecimal}>
     */
    public static function arriving(int $projectId, ?array $refs): Collection
    {
        $query = DB::table('purchase_order_lines')
            ->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_lines.order_id')
            ->join('material_request_lines', 'material_request_lines.id', '=', 'purchase_order_lines.request_line_id')
            ->where('purchase_orders.project_id', $projectId)->whereIn('purchase_orders.status', PurchaseOrder::OPEN)
            ->select('purchase_order_lines.id', 'purchase_order_lines.quantity', 'estimate_line_id', 'extra_material_id', 'order_id', 'expected_on');
        $rows = self::only($query, 'material_request_lines', $refs)->get();
        $received = self::received($rows->pluck('id')->all());

        return $rows->each(function (object $row) use ($received) {
            $row->left = decimal($row->quantity)->minus($received[$row->id] ?? 0);
            $row->expected_on = $row->expected_on === null ? null : substr($row->expected_on, 0, 10);
        });
    }

    /** @return array<string, BigDecimal> asked for and not yet ordered, by position */
    public static function requested(int $projectId, array $refs): array
    {
        $query = DB::table('material_request_lines')
            ->join('material_requests', 'material_requests.id', '=', 'material_request_lines.request_id')
            ->where('material_requests.project_id', $projectId)->whereIn('material_requests.status', MaterialRequest::OPEN)
            ->where('material_request_lines.status', '!=', 'cancelled')
            ->select('material_request_lines.id', 'quantity', 'stock_quantity', 'estimate_line_id', 'extra_material_id');
        $rows = self::only($query, 'material_request_lines', $refs)->get();
        $ordered = self::ordered($rows->pluck('id')->all(), withDrafts: false);

        return self::leftover($rows, fn (object $row) => decimal($row->quantity)->minus(decimal($row->stock_quantity ?? 0))->minus($ordered[$row->id] ?? 0));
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
     * @return array<string, Need>
     */
    public static function needs(Project $project, iterable $items, ?DrawingCheck $check = null): array
    {
        $items = collect($items);
        $check ??= DrawingCheck::needed($project, $items);
        $goods = $check?->wanting($items) ?? $items->mapWithKeys(fn (EstimateLine|ExtraMaterial $item) => [$item->ref() => ['item' => $item]])->all();
        $refs = array_keys($goods);
        [$stock, $onWay, $requested] = [self::stock($project->id, $refs), self::onWay($project->id, $refs), self::requested($project->id, $refs)];
        $alone = [];
        foreach ($goods as $ref => ['item' => $item]) {
            $here = $stock[$ref] ??= new ItemStock;
            $alone[$ref] = new Need($item instanceof EstimateLine ? $item->plan() : null, $here->used(), $here->onHand(), $onWay[$ref] ?? BigDecimal::zero(), $requested[$ref] ?? BigDecimal::zero());
        }
        $shares = $check ? new Shares($goods, $alone, $stock) : null;

        return $items->mapWithKeys(fn (EstimateLine|ExtraMaterial|Gap $item) => [$ref = $item->ref() => $shares?->need($item) ?? $alone[$ref]])->all();
    }

    /**
     * What is still to be ordered because of a question about the drawings: never more than the question needs, and never more than everything together that the material is there for.
     *
     * @param  EstimateLine|ExtraMaterial|null  $item  under what it is ordered, if it has a code already
     * @return array{Need, BigDecimal, bool} the figures that decide it, how much it is, and whether they are about more than this question
     */
    public static function lacking(Gap $gap, EstimateLine|ExtraMaterial|null $item, DrawingCheck $check): array
    {
        $needs = self::needs($check->project, array_filter([$gap->isOutside() ? $gap : null, $item]), $check);
        $own = array_shift($needs);
        $all = reset($needs) ?: $own;

        return $gap->toOrder($all)->isLessThan($gap->toOrder($own)) ? [$all, $gap->toOrder($all), true] : [$own, $gap->toOrder($own), false];
    }
}
