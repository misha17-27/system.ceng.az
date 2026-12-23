<?php

namespace App\Support;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * One supplier in one project: what was invoiced, returned and paid, and what is left of every invoice.
 * The invoices' remainders always add up to the debt.
 */
class SupplierDebt
{
    public BigDecimal $invoiced;

    public BigDecimal $returned;

    public BigDecimal $paid;

    /** Paid and not needed by any invoice yet. */
    public BigDecimal $advance;

    /** @var array<int, BigDecimal> by invoice, the oldest first */
    public array $amounts = [];

    /** @var array<int, BigDecimal> what the returned goods took off, by invoice */
    public array $credits = [];

    /** @var array<int, BigDecimal> what is still to be paid, by invoice */
    public array $left = [];

    /** @var array<string, list<array{invoice: int, receipt: ?int, quantity: BigDecimal, net: BigDecimal}>> by position */
    private array $lines = [];

    /** @var array<string, BigDecimal> by position */
    private array $received = [];

    /** @var array<string, array<int, BigDecimal>> by position and receipt line */
    private array $back = [];

    /** @var array<int, BigDecimal> by invoice, 0 for an advance */
    private array $payments = [];

    public function __construct(public readonly int $supplierId, public readonly int $projectId)
    {
        $this->invoiced = $this->returned = $this->paid = $this->advance = BigDecimal::zero()->toScale(2);
    }

    /** A line of a posted invoice. Invoices come from the oldest to the newest. */
    public function bill(string $ref, object $row): void
    {
        $sum = decimal($row->quantity)->multipliedBy(decimal($row->price))->toScale(2, RoundingMode::HalfUp);
        $net = $sum->minus(self::money($row->discount));
        $amount = $net->plus(self::money($row->delivery));
        $this->amounts[$row->invoice_id] = ($this->amounts[$row->invoice_id] ?? BigDecimal::zero())->plus($amount);
        $this->invoiced = $this->invoiced->plus($amount);
        $this->lines[$ref][] = ['invoice' => (int) $row->invoice_id, 'receipt' => $row->receipt_line_id === null ? null : (int) $row->receipt_line_id, 'quantity' => decimal($row->quantity), 'net' => $net];
    }

    /** Goods that came from this supplier or went back to it. A reverse movement goes the other way round. */
    public function moved(string $ref, object $row): void
    {
        $quantity = decimal($row->quantity);
        if ($row->kind === 'receipt') {
            $this->received[$ref] = $this->received($ref)->plus($row->to_place !== null ? $quantity : $quantity->negated());
        } else {
            $this->back[$ref][$row->receipt_line_id] = ($this->back[$ref][$row->receipt_line_id] ?? BigDecimal::zero())->plus($row->to_place === null ? $quantity : $quantity->negated());
        }
    }

    public function pay(object $row): void
    {
        $amount = self::money($row->amount);
        $this->payments[$row->invoice_id ?? 0] = ($this->payments[$row->invoice_id ?? 0] ?? BigDecimal::zero())->plus($amount);
        $this->paid = $this->paid->plus($amount);
    }

    private static function money(mixed $value): BigDecimal
    {
        return decimal($value)->toScale(2, RoundingMode::HalfUp);
    }

    public function received(string $ref): BigDecimal
    {
        return $this->received[$ref] ?? BigDecimal::zero();
    }

    public function billed(string $ref): BigDecimal
    {
        return array_reduce($this->lines[$ref] ?? [], fn (BigDecimal $sum, array $line) => $sum->plus($line['quantity']), BigDecimal::zero());
    }

    /** Counts what is left, once every row is here. */
    public function settle(): static
    {
        foreach ($this->back as $ref => $back) {
            $this->credit((string) $ref, $back);
        }
        // An advance, and what was paid for an invoice that has been cancelled since.
        $free = array_reduce(array_diff_key($this->payments, $this->amounts), fn (BigDecimal $sum, BigDecimal $amount) => $sum->plus($amount), BigDecimal::zero());
        foreach ($this->amounts as $invoice => $amount) {
            $left = $amount->minus($this->credits[$invoice] ?? 0)->minus($this->payments[$invoice] ?? 0);
            $free = $free->plus(BigDecimal::max($left->negated(), 0));
            $this->left[$invoice] = BigDecimal::max($left, 0);
        }
        foreach ($this->left as $invoice => $left) {
            $part = BigDecimal::min($left, $free);
            $this->left[$invoice] = $left->minus($part)->toScale(2);
            $free = $free->minus($part);
        }
        $this->advance = $free->toScale(2);

        return $this;
    }

    /**
     * Returned goods take off only what they were invoiced for: a supplier may have left them out of the invoice.
     *
     * @param  array<int, BigDecimal>  $back  by receipt line
     */
    private function credit(string $ref, array $back): void
    {
        $returned = array_reduce($back, fn (BigDecimal $sum, BigDecimal $quantity) => $sum->plus($quantity), BigDecimal::zero());
        $kept = $this->received($ref)->minus($returned);
        $credit = BigDecimal::min($returned, $this->billed($ref)->minus($kept));
        $lines = array_reverse($this->lines[$ref] ?? []);
        // First the invoice of that very receipt, then the newest one.
        foreach ($back as $receipt => $quantity) {
            $credit = $credit->minus($this->takeOff($lines, BigDecimal::min($quantity, $credit), $receipt));
        }
        $this->takeOff($lines, $credit, null);
    }

    /** @return BigDecimal how much of the quantity has found its invoice */
    private function takeOff(array &$lines, BigDecimal $quantity, ?int $receipt): BigDecimal
    {
        $taken = BigDecimal::zero();
        foreach ($lines as &$line) {
            $part = BigDecimal::min($line['quantity'], $quantity->minus($taken));
            if (! $part->isPositive() || ($receipt !== null && $line['receipt'] !== $receipt)) {
                continue;
            }
            $sum = $line['net']->multipliedBy($part)->dividedBy($line['quantity'], 2, RoundingMode::HalfUp);
            $line = [...$line, 'quantity' => $line['quantity']->minus($part), 'net' => $line['net']->minus($sum)];
            $this->credits[$line['invoice']] = ($this->credits[$line['invoice']] ?? BigDecimal::zero())->plus($sum);
            $this->returned = $this->returned->plus($sum);
            $taken = $taken->plus($part);
        }

        return $taken;
    }

    public function debt(): BigDecimal
    {
        return array_reduce($this->left, fn (BigDecimal $sum, BigDecimal $left) => $sum->plus($left), BigDecimal::zero()->toScale(2));
    }
}
