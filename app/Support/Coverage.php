<?php

namespace App\Support;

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
     * @param  ?int  $draft  counts this invoice as if it were posted already
     * @return array<string, self> by "supplier.project.position"
     */
    public static function load(?array $projectIds = null, ?int $supplierId = null, ?int $draft = null): array
    {
        $found = [];
        $of = function (object $row) use (&$found): self {
            return $found["{$row->supplier_id}.{$row->project_id}.".Supply::ref($row)] ??= new self((int) $row->supplier_id, (int) $row->project_id);
        };
        $moves = DB::table('stock_movements')->join('receipt_lines', 'receipt_lines.id', '=', 'stock_movements.receipt_line_id')->join('receipts', 'receipts.id', '=', 'receipt_lines.receipt_id')
            ->whereIn('stock_movements.kind', ['receipt', 'supplier_return'])->where('stock_movements.owner', 'company')->whereNotNull('receipts.supplier_id')
            // What was turned back has never happened.
            ->whereNull('stock_movements.reverses_id')->whereNotExists(fn (Builder $query) => $query->from('stock_movements as undone')->whereColumn('undone.reverses_id', 'stock_movements.id'))
            ->when($projectIds !== null, fn (Builder $query) => $query->whereIn('stock_movements.project_id', $projectIds))->when($supplierId, fn (Builder $query) => $query->where('receipts.supplier_id', $supplierId))
            ->orderBy('stock_movements.id')
            ->get(['receipts.supplier_id', 'stock_movements.project_id', 'stock_movements.estimate_line_id', 'stock_movements.extra_material_id', 'receipt_line_id', 'kind', 'stock_movements.quantity', 'happened_on']);
        foreach ($moves as $row) {
            $of($row)->moved($row);
        }
        $lines = DB::table('invoice_lines')->join('invoices', 'invoices.id', '=', 'invoice_lines.invoice_id')
            ->where(fn (Builder $query) => $query->where('invoices.status', 'posted')->when($draft, fn (Builder $query) => $query->orWhere('invoices.id', $draft)))
            ->when($projectIds !== null, fn (Builder $query) => $query->whereIn('invoice_lines.project_id', $projectIds))->when($supplierId, fn (Builder $query) => $query->where('invoices.supplier_id', $supplierId))
            ->orderBy('invoices.dated_on')->orderBy('invoices.id')->orderBy('invoice_lines.id')
            ->get(['invoices.supplier_id', 'invoices.dated_on', 'invoice_lines.*']);
        foreach ($lines as $row) {
            $quantity = decimal($row->quantity);
            $of($row)->bills[$row->id] = ['quantity' => $quantity, 'price' => decimal($row->price ?? 0), 'day' => substr($row->dated_on, 0, 10), 'receipt' => (int) $row->receipt_line_id, 'rest' => $quantity];
        }

        return array_map(fn (self $coverage) => $coverage->settle(), $found);
    }

    /** @return array<int, BigDecimal> what the invoices of a project say about the price, by receipt line; the average if there are several */
    public static function prices(int $projectId): array
    {
        $prices = [];
        foreach (self::load([$projectId]) as $coverage) {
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
