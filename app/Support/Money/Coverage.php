<?php

namespace App\Support\Money;

use App\Support\Supply\Supply;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Which goods every invoice line is about: one position of one supplier in one project, day after day.
 * A line made from a receipt is about that receipt first. A typed one, or what is left of the other, is about the oldest
 * goods that had no invoice on its day, and if there are too few of them, about those that come next. What is owed for
 * returned goods, the price of a delivery and what is still to be invoiced all follow from this and are never counted apart.
 */
class Coverage
{
    /** How much of the sum of a line is installation, as somebody has said last. Null: none, or nobody knows how much. */
    private const LABOUR = '(select amount from invoice_line_labours where invoice_line_id = invoice_lines.id order by id desc limit 1)';

    /** @var array<int, array{BigDecimal, string}> quantity and day by receipt line */
    private array $arrivals = [];

    /** @var array<int, ?string> what the receipt says that one unit costs, by receipt line */
    private array $agreed = [];

    /** @var array<int, array{quantity: BigDecimal, price: BigDecimal, day: string, receipt: int, rest: BigDecimal}> by invoice line, the oldest invoice first; the price is that of the goods alone, "rest" has no goods yet */
    private array $bills = [];

    /** @var list<array{int, BigDecimal, string}> receipt line, quantity and day */
    private array $returns = [];

    /** @var array<int, BigDecimal> by receipt line, the oldest first: it is here and in no invoice yet */
    public array $open = [];

    /** @var array<int, BigDecimal> by receipt line: it went back before any invoice had it */
    private array $gone = [];

    /** @var list<int> invoice lines whose day has come: goods that arrive later are for them first */
    private array $waiting = [];

    /** @var list<object{bill: int, receipt: int, quantity: BigDecimal, back: BigDecimal}> "back" is how much of it was returned */
    public array $parts = [];

    private function __construct(public readonly int $supplier_id, public readonly int $project_id) {}

    /**
     * @param  ?array<int>  $projectIds  null for all
     * @param  int|array<int>|null  $supplierId  one, several, or null for all
     * @param  ?int  $draft  counts this invoice as if it were posted already
     * @param  ?array<string>  $refs  only these positions, null for all
     * @return array<string, self> by "supplier.project.position"
     */
    public static function load(?array $projectIds = null, int|array|null $supplierId = null, ?int $draft = null, ?array $refs = null): array
    {
        $found = [];
        $of = function (object $row) use (&$found): self {
            return $found["{$row->supplier_id}.{$row->project_id}.".Supply::ref($row)] ??= new self((int) $row->supplier_id, (int) $row->project_id);
        };
        $few = $refs !== null || self::isFew($supplierId, $projectIds);
        $moves = Supply::only(self::moves($projectIds, $supplierId, $few), 'stock_movements', $refs)->whereIn('kind', ['receipt', 'supplier_return'])->orderBy('stock_movements.id')
            ->get(['receipts.supplier_id', 'stock_movements.project_id', 'stock_movements.estimate_line_id', 'stock_movements.extra_material_id', 'receipt_line_id', 'kind', 'stock_movements.quantity', 'happened_on', 'receipt_lines.price']);
        foreach ($moves as $row) {
            $of($row)->moved($row);
        }
        // A line of installation is no goods: nothing of it ever comes or goes back.
        $lines = DB::table('invoice_lines')->join('invoices', 'invoices.id', '=', 'invoice_lines.invoice_id')->where('invoice_lines.is_labour', false)
            ->where(fn (Builder $query) => $query->where('invoices.status', 'posted')->when($draft, fn (Builder $query) => $query->orWhere('invoices.id', $draft)))
            ->when($projectIds !== null, fn (Builder $query) => $query->whereIn(aside('invoice_lines.project_id', $few), $projectIds))->when($supplierId !== null, fn (Builder $query) => $query->whereIn('invoices.supplier_id', (array) $supplierId))
            ->orderBy('invoices.dated_on')->orderBy('invoices.id')->orderBy('invoice_lines.id');
        foreach (Supply::only($lines, 'invoice_lines', $refs)->get(['invoices.supplier_id', 'invoices.dated_on', 'invoice_lines.*', DB::raw(self::LABOUR.' as labour')]) as $row) {
            $quantity = decimal($row->quantity);
            $of($row)->bills[$row->id] = ['quantity' => $quantity, 'price' => self::priceOf($row, $quantity), 'day' => substr($row->dated_on, 0, 10), 'receipt' => (int) $row->receipt_line_id, 'rest' => $quantity];
        }

        return array_map(fn (self $coverage) => $coverage->settle(), $found);
    }

    /** One unit of the goods, without the installation that was sold along with them. As long as nobody knows how much that is, all of the sum is goods. */
    private static function priceOf(object $row, BigDecimal $quantity): BigDecimal
    {
        $price = decimal($row->price ?? 0);

        // In a draft the quantity may not be typed yet. Not rounded to a qəpik: it is multiplied by the quantity again.
        return $row->labour === null || ! $quantity->isPositive() ? $price
            : $quantity->multipliedBy($price)->toScale(2, RoundingMode::HalfUp)->minus(decimal($row->labour))->dividedBy($quantity, 10, RoundingMode::HalfUp);
    }

    /** Whether to begin with the suppliers and only to check the projects: a supplier has far fewer documents than a project. */
    public static function isFew(int|array|null $supplierId, ?array $projectIds): bool
    {
        return $supplierId !== null && count((array) $supplierId) <= count($projectIds ?? []);
    }

    /** What the company got from suppliers and gave back to them. What was turned back has never happened. */
    private static function moves(?array $projectIds, int|array|null $supplierId, bool $few = false): Builder
    {
        return DB::table('stock_movements')->join('receipt_lines', 'receipt_lines.id', '=', 'stock_movements.receipt_line_id')->join('receipts', 'receipts.id', '=', 'receipt_lines.receipt_id')
            ->where('stock_movements.owner', 'company')->whereNotNull('receipts.supplier_id')
            ->whereNull('stock_movements.reverses_id')->whereNotExists(fn (Builder $query) => $query->from('stock_movements as undone')->whereColumn('undone.reverses_id', 'stock_movements.id'))
            ->when($projectIds !== null, fn (Builder $query) => $query->whereIn(aside('stock_movements.project_id', $few), $projectIds))->when($supplierId !== null, fn (Builder $query) => $query->whereIn('receipts.supplier_id', (array) $supplierId));
    }

    /**
     * How much of what was invoiced went back, by invoice line. Little is ever given back, so only those positions are gone through.
     *
     * @param  ?array<int>  $projectIds  null for all
     * @param  int|array<int>|null  $supplierId  one, several, or null for all
     * @return array<int, BigDecimal>
     */
    public static function givenBack(?array $projectIds = null, int|array|null $supplierId = null): array
    {
        $back = self::moves($projectIds, $supplierId)->where('kind', 'supplier_return')->get(['stock_movements.project_id', 'stock_movements.estimate_line_id', 'stock_movements.extra_material_id']);
        $quantities = [];
        foreach ($back->isEmpty() ? [] : self::load($back->pluck('project_id')->unique()->values()->all(), $supplierId, refs: $back->map(Supply::ref(...))->unique()->values()->all()) as $coverage) {
            $quantities += $coverage->returned();
        }

        return $quantities;
    }

    /**
     * What one unit of accepted goods has cost, as a page shows it; the average if there are several prices. The invoice counts before the order.
     *
     * @param  ?array<string>  $refs  only of these positions, null for all
     * @return array<int, object{price: BigDecimal, isInvoiced: bool}> by receipt line, without those that have no price
     */
    public static function prices(int $projectId, ?array $refs = null): array
    {
        $prices = [];
        foreach (self::priced([$projectId], $refs) as $rows) {
            $quantity = $sum = $isInvoiced = [];
            foreach ($rows as $row) {
                if ($row->price !== null && $row->whole->isPositive()) {
                    $quantity[$row->receipt] = $row->whole->plus($quantity[$row->receipt] ?? 0);
                    $sum[$row->receipt] = $row->whole->multipliedBy($row->price)->plus($sum[$row->receipt] ?? 0);
                    $isInvoiced[$row->receipt] = $row->isInvoiced || ($isInvoiced[$row->receipt] ?? false);
                }
            }
            foreach ($sum as $receipt => $all) {
                $prices[$receipt] = (object) ['price' => $all->dividedBy($quantity[$receipt], 4, RoundingMode::HalfUp), 'isInvoiced' => $isInvoiced[$receipt]];
            }
        }

        return $prices;
    }

    /**
     * The same as rows for ItemStock::buy(), without what went back.
     *
     * @param  array<string>  $refs
     * @return array<int, array<string, list<object>>> by project and position
     */
    public static function goods(array $projectIds, array $refs): array
    {
        $goods = [];
        foreach (self::priced($projectIds, $refs) as $key => $rows) {
            [, $project, $ref] = explode('.', $key, 3);
            $goods[$project][$ref] = [...$goods[$project][$ref] ?? [], ...$rows];
        }

        return $goods;
    }

    /**
     * Positions whose invoices say something else about the price than their receipts. Nearly always both say the same, and then nobody has to go through them receipt by receipt.
     *
     * @param  ?array<string>  $refs  only of these positions, null for all
     * @return array<int, list<string>> by project
     */
    public static function repriced(array $projectIds, ?array $refs = null): array
    {
        $lines = fn () => Supply::only(DB::table('invoice_lines')->join('invoices', 'invoices.id', '=', 'invoice_lines.invoice_id')->leftJoin('receipt_lines', 'receipt_lines.id', '=', 'invoice_lines.receipt_line_id')
            ->whereIn(aside('invoice_lines.project_id', $refs !== null), $projectIds)->where('invoices.status', 'posted')->where('invoice_lines.is_labour', false), 'invoice_lines', $refs);
        $of = ['invoice_lines.project_id', 'invoice_lines.estimate_line_id', 'invoice_lines.extra_material_id'];
        $other = $lines()->where(fn (Builder $query) => $query->whereNull('receipt_lines.price')->orWhereColumn('receipt_lines.price', '<>', 'invoice_lines.price')
            ->orWhereExists(fn (Builder $labour) => $labour->from('invoice_line_labours')->whereColumn('invoice_line_labours.invoice_line_id', 'invoice_lines.id'))
            // A receipt that was turned back: its invoice is about other goods now.
            ->orWhereExists(fn (Builder $undone) => $undone->from('stock_movements')->whereColumn('stock_movements.receipt_line_id', 'receipt_lines.id')->where('kind', 'receipt')->whereNotNull('reverses_id')))->distinct()->get($of);
        // More invoiced than was brought: the rest of the invoice is about other goods as well.
        $more = $lines()->groupBy(...$of, ...['receipt_lines.id', 'receipt_lines.quantity'])->havingRaw('sum(invoice_lines.quantity) > receipt_lines.quantity')->get($of);
        $found = [];
        foreach ($other->concat($more) as $row) {
            $found[$row->project_id][] = Supply::ref($row);
        }

        return array_map(fn (array $positions) => array_values(array_unique($positions)), $found);
    }

    /**
     * Accepted goods piece by piece with what they have cost: the price of the invoice without the installation in it, and what no invoice is about yet keeps the price of its receipt.
     *
     * @return array<string, list<object{receipt: int, to_place: string, whole: BigDecimal, quantity: BigDecimal, price: ?BigDecimal, isInvoiced: bool}>> by "supplier.project.position"; "quantity" is without what went back
     */
    private static function priced(array $projectIds, ?array $refs): array
    {
        return array_map(fn (self $coverage) => $coverage->pieces(), self::load($projectIds, refs: $refs));
    }

    private function pieces(): array
    {
        $rows = $quantity = $sum = [];
        $piece = fn (int $receipt, BigDecimal $whole, BigDecimal $left, ?BigDecimal $price, bool $isInvoiced) => (object) ['receipt' => $receipt, 'to_place' => 'stock', 'whole' => $whole, 'quantity' => $left, 'price' => $price, 'isInvoiced' => $isInvoiced];
        foreach ($this->parts as $part) {
            $price = $this->bills[$part->bill]['price'];
            $quantity[$part->receipt] = $part->quantity->plus($quantity[$part->receipt] ?? 0);
            $sum[$part->receipt] = $part->quantity->multipliedBy($price)->plus($sum[$part->receipt] ?? 0);
            $rows[] = $piece($part->receipt, $part->quantity, $part->quantity->minus($part->back), $price, true);
        }
        foreach ($this->open as $receipt => $left) {
            // Goods that came without a price cost what the invoices say about the rest of them.
            $rows[] = $piece($receipt, $left, $left, match (true) {
                $this->agreed[$receipt] !== null => decimal($this->agreed[$receipt]),
                isset($sum[$receipt]) => $sum[$receipt]->dividedBy($quantity[$receipt], 10, RoundingMode::HalfUp),
                default => null,
            }, false);
        }

        return $rows;
    }

    /**
     * What goods that went back have taken off the debt to a supplier, day by day. A return counts from its own day until the day it was turned back, but not before there is an invoice that it could be about.
     *
     * @param  list<int>  $projectIds
     * @return list<object{day: string, project_id: int, ref: string, amount: BigDecimal}> "amount" is what the debt has changed by, position by position
     */
    public static function credits(array $projectIds, int $supplierId): array
    {
        $found = [];
        foreach (self::history($projectIds, [$supplierId]) as $goods) {
            $before = Debts::sum([]);
            foreach ($goods->days as $day => $back) {
                $debt = new SupplierDebt($supplierId, $goods->project_id);
                foreach ($back as $bill => $quantity) {
                    $debt->credit($goods->bills[$bill], $quantity);
                }
                if (! $debt->returned->isEqualTo($before)) {
                    $found[] = (object) ['day' => $day, 'project_id' => $goods->project_id, 'ref' => $goods->ref, 'amount' => $before->minus($debt->returned)];
                    $before = $debt->returned;
                }
            }
        }

        return $found;
    }

    /**
     * How much of what was invoiced had gone back by the end of a day, for every day on which that has changed.
     *
     * @param  list<int>  $projectIds
     * @param  list<int>  $supplierIds
     * @param  list<string>  $refs  only these positions
     * @return array<int, array<string, BigDecimal>> by invoice line and by day, the oldest day first; only lines of which something was ever given back
     */
    public static function returnedByDay(array $projectIds, array $supplierIds, array $refs): array
    {
        $found = [];
        foreach (self::history($projectIds, $supplierIds, $refs) as $goods) {
            foreach (array_keys(array_replace([], ...array_values($goods->days))) as $bill) {
                $found[$bill] = array_map(fn (array $back) => $back[$bill] ?? BigDecimal::zero(), $goods->days);
            }
        }

        return $found;
    }

    /**
     * Goods of which something was ever given back, as they stood at the end of every day on which something happened to them.
     * Every day is counted from the documents of the days before it, so a day that is over changes only when somebody writes a document for an earlier day.
     *
     * @param  list<int>  $projectIds
     * @param  list<int>  $supplierIds
     * @param  ?list<string>  $refs  only these positions, null for all
     * @return iterable<object{project_id: int, ref: string, bills: array<int, object>, days: array<string, array<int, BigDecimal>>}> one position of one supplier after another: the lines of its invoices, and by day how much of which line had gone back
     */
    private static function history(array $projectIds, array $supplierIds, ?array $refs = null): iterable
    {
        $moves = fn (?array $refs) => Supply::only(DB::table('stock_movements')->join('receipt_lines', 'receipt_lines.id', '=', 'stock_movements.receipt_line_id')->join('receipts', 'receipts.id', '=', 'receipt_lines.receipt_id')
            ->where('stock_movements.owner', 'company')->whereIntegerInRaw('receipts.supplier_id', $supplierIds)->whereIn(aside('stock_movements.project_id'), $projectIds)->whereNull('stock_movements.reverses_id'), 'stock_movements', $refs);
        // Little is ever given back, so only those positions are gone through.
        $refs = $refs === [] ? [] : $moves($refs)->where('kind', 'supplier_return')->get(['stock_movements.estimate_line_id', 'stock_movements.extra_material_id'])->map(Supply::ref(...))->unique()->values()->all();
        if ($refs === []) {
            return;
        }
        $day = fn (?string $time) => $time === null ? null : substr($time, 0, 10);
        $papers = [];
        $moved = $moves($refs)->leftJoin('stock_movements as undone', 'undone.reverses_id', '=', 'stock_movements.id')->whereIn('stock_movements.kind', ['receipt', 'supplier_return'])->orderBy('stock_movements.id')
            ->get(['receipts.supplier_id', 'stock_movements.project_id', 'stock_movements.estimate_line_id', 'stock_movements.extra_material_id', 'stock_movements.receipt_line_id', 'stock_movements.kind', 'stock_movements.quantity', 'stock_movements.happened_on', 'undone.happened_on as until']);
        foreach ($moved as $row) {
            [$row->from, $row->until] = [$day($row->happened_on), $day($row->until)];
            $papers["{$row->supplier_id}.{$row->project_id}.".Supply::ref($row)][] = $row;
        }
        $billed = Supply::only(DB::table('invoice_lines')->join('invoices', 'invoices.id', '=', 'invoice_lines.invoice_id')->whereIntegerInRaw('invoices.supplier_id', $supplierIds)->whereNotNull('invoices.posted_at')->where('invoice_lines.is_labour', false), 'invoice_lines', $refs)
            ->orderBy('invoices.dated_on')->orderBy('invoices.id')->orderBy('invoice_lines.id')->get(['invoice_lines.*', 'invoices.supplier_id', 'invoices.dated_on', 'invoices.cancelled_at']);
        foreach ($billed as $row) {
            // An invoice for a day that has not come yet may be cancelled before it.
            [$row->kind, $row->from, $row->until] = ['bill', $day($row->dated_on), $row->cancelled_at === null ? null : max($day($row->cancelled_at), $day($row->dated_on))];
            $papers["{$row->supplier_id}.{$row->project_id}.".Supply::ref($row)][] = $row;
        }
        foreach ($papers as $key => $rows) {
            [$supplier, $project, $ref] = explode('.', $key, 3);
            $days = array_unique(array_filter([...array_column($rows, 'from'), ...array_column($rows, 'until')]));
            sort($days);
            $back = [];
            foreach ($days as $today) {
                $state = new self((int) $supplier, (int) $project);
                foreach ($rows as $row) {
                    if ($row->from <= $today && ($row->until === null || $row->until > $today)) {
                        $row->kind === 'bill' ? $state->bills[$row->id] = ['quantity' => decimal($row->quantity), 'price' => decimal($row->price ?? 0), 'day' => $row->from, 'receipt' => (int) $row->receipt_line_id, 'rest' => decimal($row->quantity)] : $state->moved($row);
                    }
                }
                $back[$today] = $state->settle()->returned();
            }
            yield (object) ['project_id' => (int) $project, 'ref' => $ref, 'bills' => array_column(array_filter($rows, fn (object $row) => $row->kind === 'bill'), null, 'id'), 'days' => $back];
        }
    }

    private function moved(object $row): void
    {
        [$receipt, $quantity, $day] = [(int) $row->receipt_line_id, decimal($row->quantity), substr($row->happened_on, 0, 10)];
        if ($row->kind === 'receipt') {
            [$this->arrivals[$receipt], $this->agreed[$receipt]] = [[$quantity, $day], $row->price ?? null];
        } else {
            $this->returns[] = [$receipt, $quantity, $day];
        }
    }

    /** All that came, returned goods included. */
    public function received(): BigDecimal
    {
        return array_reduce($this->arrivals, fn (BigDecimal $sum, array $arrival) => $sum->plus($arrival[0]), BigDecimal::zero());
    }

    public function billed(): BigDecimal
    {
        return array_reduce($this->bills, fn (BigDecimal $sum, array $bill) => $sum->plus($bill['quantity']), BigDecimal::zero());
    }

    /** @return list<array{quantity: BigDecimal, price: BigDecimal, day: string, receipt: int, rest: BigDecimal}> what was invoiced and has not come yet, "rest" is how much */
    public function ahead(): array
    {
        return array_values(array_filter($this->bills, fn (array $bill) => $bill['rest']->isPositive()));
    }

    /** @return array<int> the receipt lines that an invoice line is about */
    public function receipts(int $bill): array
    {
        return array_values(array_unique(array_column(array_filter($this->parts, fn (object $part) => $part->bill === $bill), 'receipt')));
    }

    /** @return array<int, BigDecimal> how much of what was invoiced went back, by invoice line */
    public function returned(): array
    {
        $sums = [];
        foreach ($this->parts as $part) {
            $sums[$part->bill] = $part->back->plus($sums[$part->bill] ?? 0);
        }

        return array_filter($sums, fn (BigDecimal $sum) => $sum->isPositive());
    }

    /** Goes through everything in the order it happened. On the same day goods come first, then their invoice, then returns. */
    private function settle(): static
    {
        $steps = [];
        foreach ($this->arrivals as $receipt => [$quantity, $day]) {
            $steps[] = [$day, 0, $receipt, fn () => $this->arrive($receipt, $quantity)];
        }
        foreach (array_keys($this->bills) as $order => $bill) {
            // A line made from a receipt waits for that receipt, whatever day is on the paper.
            $day = max($this->bills[$bill]['day'], $this->arrivals[$this->bills[$bill]['receipt']][1] ?? '');
            $steps[] = [$day, 1, $order, fn () => $this->bill($bill)];
        }
        foreach ($this->returns as $order => [$receipt, $quantity, $day]) {
            // On an earlier day the receipt may have been turned back already and the return not yet, see credits().
            if (isset($this->arrivals[$receipt])) {
                $steps[] = [max($day, $this->arrivals[$receipt][1]), 2, $order, fn () => $this->sendBack($receipt, $quantity)];
            }
        }
        usort($steps, fn (array $a, array $b) => array_slice($a, 0, 3) <=> array_slice($b, 0, 3));
        foreach ($steps as [, , , $step]) {
            $step();
        }
        // Invoiced, and nothing has come that it could be about: then it is about what went back.
        foreach ($this->waiting as $bill) {
            $this->take($bill, array_keys($this->gone), gone: true);
        }

        return $this;
    }

    private function arrive(int $receipt, BigDecimal $quantity): void
    {
        [$this->open[$receipt], $this->gone[$receipt]] = [$quantity, BigDecimal::zero()];
        $own = array_keys(array_filter($this->bills, fn (array $bill) => $bill['receipt'] === $receipt));
        foreach ([...$own, ...$this->waiting] as $bill) {
            $this->take($bill, [$receipt]);
        }
    }

    private function bill(int $bill): void
    {
        $known = count($this->parts);
        $this->take($bill, array_keys($this->open));
        // Part of the same deliveries may have gone back before the invoice was written, and is in it all the same.
        $this->take($bill, array_column(array_slice($this->parts, $known), 'receipt'), gone: true);
        $this->waiting[] = $bill;
    }

    /** What no invoice had goes first, because the supplier leaves it out. Then the newest invoice. */
    private function sendBack(int $receipt, BigDecimal $quantity): void
    {
        $free = BigDecimal::min($quantity, $this->open[$receipt]);
        [$this->open[$receipt], $this->gone[$receipt]] = [$this->open[$receipt]->minus($free), $this->gone[$receipt]->plus($free)];
        $rest = $quantity->minus($free);
        foreach (array_reverse($this->parts) as $part) {
            if ($part->receipt === $receipt) {
                $back = BigDecimal::min($rest, $part->quantity->minus($part->back));
                [$part->back, $rest] = [$part->back->plus($back), $rest->minus($back)];
            }
        }
    }

    /**
     * Finds goods for what is left of an invoice line.
     *
     * @param  array<int>  $receipts  in these, one after another
     * @param  bool  $gone  among what went back, and not among what is here
     */
    private function take(int $bill, array $receipts, bool $gone = false): void
    {
        $goods = $gone ? 'gone' : 'open';
        foreach ($receipts as $receipt) {
            $part = BigDecimal::min($this->bills[$bill]['rest'], $this->{$goods}[$receipt]);
            if ($part->isPositive()) {
                $this->{$goods}[$receipt] = $this->{$goods}[$receipt]->minus($part);
                $this->bills[$bill]['rest'] = $this->bills[$bill]['rest']->minus($part);
                $this->parts[] = (object) ['bill' => $bill, 'receipt' => $receipt, 'quantity' => $part, 'back' => $gone ? $part : BigDecimal::zero()];
            }
        }
    }
}
