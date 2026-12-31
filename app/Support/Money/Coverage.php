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
    /** @var array<int, array{BigDecimal, string}> quantity and day by receipt line */
    private array $arrivals = [];

    /** @var array<int, array{quantity: BigDecimal, price: BigDecimal, day: string, receipt: int, rest: BigDecimal}> by invoice line, the oldest invoice first; "rest" has no goods yet */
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
            ->get(['receipts.supplier_id', 'stock_movements.project_id', 'stock_movements.estimate_line_id', 'stock_movements.extra_material_id', 'receipt_line_id', 'kind', 'stock_movements.quantity', 'happened_on']);
        foreach ($moves as $row) {
            $of($row)->moved($row);
        }
        $lines = DB::table('invoice_lines')->join('invoices', 'invoices.id', '=', 'invoice_lines.invoice_id')
            ->where(fn (Builder $query) => $query->where('invoices.status', 'posted')->when($draft, fn (Builder $query) => $query->orWhere('invoices.id', $draft)))
            ->when($projectIds !== null, fn (Builder $query) => $query->whereIn(aside('invoice_lines.project_id', $few), $projectIds))->when($supplierId !== null, fn (Builder $query) => $query->whereIn('invoices.supplier_id', (array) $supplierId))
            ->orderBy('invoices.dated_on')->orderBy('invoices.id')->orderBy('invoice_lines.id');
        foreach (Supply::only($lines, 'invoice_lines', $refs)->get(['invoices.supplier_id', 'invoices.dated_on', 'invoice_lines.*']) as $row) {
            $quantity = decimal($row->quantity);
            $of($row)->bills[$row->id] = ['quantity' => $quantity, 'price' => decimal($row->price ?? 0), 'day' => substr($row->dated_on, 0, 10), 'receipt' => (int) $row->receipt_line_id, 'rest' => $quantity];
        }

        return array_map(fn (self $coverage) => $coverage->settle(), $found);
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
     * What the invoices of a project say about the price; the average if there are several.
     *
     * @param  int|array<int>  $projectId  one, or several at once
     * @param  ?array<string>  $refs  only of these positions, null for all
     * @return array<int, BigDecimal> by receipt line
     */
    public static function prices(int|array $projectId, ?array $refs = null): array
    {
        $prices = [];
        foreach (self::load((array) $projectId, refs: $refs) as $coverage) {
            $quantity = $sum = [];
            foreach ($coverage->parts as $part) {
                $quantity[$part->receipt] = $part->quantity->plus($quantity[$part->receipt] ?? 0);
                $sum[$part->receipt] = $part->quantity->multipliedBy($coverage->bills[$part->bill]['price'])->plus($sum[$part->receipt] ?? 0);
            }
            foreach ($sum as $receipt => $all) {
                // Not rounded to a qəpik: it is multiplied by the quantity again.
                $prices[$receipt] = $all->dividedBy($quantity[$receipt], 10, RoundingMode::HalfUp);
            }
        }

        return $prices;
    }

    private function moved(object $row): void
    {
        [$receipt, $quantity, $day] = [(int) $row->receipt_line_id, decimal($row->quantity), substr($row->happened_on, 0, 10)];
        if ($row->kind === 'receipt') {
            $this->arrivals[$receipt] = [$quantity, $day];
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
            $steps[] = [max($day, $this->arrivals[$receipt][1]), 2, $order, fn () => $this->sendBack($receipt, $quantity)];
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
