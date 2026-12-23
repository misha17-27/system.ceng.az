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

    /** @var array<int, array{invoice: int, quantity: BigDecimal, net: BigDecimal}> by invoice line */
    private array $lines = [];

    /** @var array<int, BigDecimal> by invoice, 0 for an advance */
    private array $payments = [];

    public function __construct(public readonly int $supplierId, public readonly int $projectId)
    {
        $this->invoiced = $this->returned = $this->paid = $this->advance = BigDecimal::zero()->toScale(2);
    }

    /** A line of a posted invoice. Invoices come from the oldest to the newest. */
    public function bill(object $row): void
    {
        $sum = decimal($row->quantity)->multipliedBy(decimal($row->price))->toScale(2, RoundingMode::HalfUp);
        $net = $sum->minus(self::money($row->discount));
        $amount = $net->plus(self::money($row->delivery));
        $this->amounts[$row->invoice_id] = ($this->amounts[$row->invoice_id] ?? BigDecimal::zero())->plus($amount);
        $this->invoiced = $this->invoiced->plus($amount);
        $this->lines[$row->id] = ['invoice' => (int) $row->invoice_id, 'quantity' => decimal($row->quantity), 'net' => $net];
    }

    /** Goods of this line went back and take off what was to be paid for them, their share of the discount included. The delivery was made and stays. */
    public function credit(int $line, BigDecimal $quantity): void
    {
        ['invoice' => $invoice, 'quantity' => $all, 'net' => $net] = $this->lines[$line];
        $sum = $net->multipliedBy($quantity)->dividedBy($all, 2, RoundingMode::HalfUp);
        $this->credits[$invoice] = ($this->credits[$invoice] ?? BigDecimal::zero())->plus($sum);
        $this->returned = $this->returned->plus($sum);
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

    /** Counts what is left, once every row is here. */
    public function settle(): static
    {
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

    public function debt(): BigDecimal
    {
        return array_reduce($this->left, fn (BigDecimal $sum, BigDecimal $left) => $sum->plus($left), BigDecimal::zero()->toScale(2));
    }
}
