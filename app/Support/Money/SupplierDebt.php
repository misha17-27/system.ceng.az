<?php

namespace App\Support\Money;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * One supplier in one project: what was invoiced, returned and paid, and what is left of every invoice.
 * The invoices' remainders always add up to the debt. Where all invoices are taken together, they are one here, and its number is 0. See Debts::totals().
 */
class SupplierDebt
{
    public BigDecimal $invoiced;

    public BigDecimal $returned;

    public BigDecimal $paid;

    /** Delivery less the discount: a cost of its own, whatever becomes of the goods. The discount on what went back is gone with it. */
    public BigDecimal $beside;

    /** Paid and not needed by any invoice yet. */
    public BigDecimal $advance;

    /** Given back although by now it is no advance, and so owed again. */
    public BigDecimal $short;

    /** @var array<int, BigDecimal> by invoice, the oldest first */
    public array $amounts = [];

    /** @var array<int, BigDecimal> what the returned goods took off, by invoice */
    public array $credits = [];

    /** @var array<int, BigDecimal> what is still to be paid, by invoice */
    public array $left = [];

    /** @var array<int, BigDecimal> by invoice, 0 for an advance */
    private array $payments = [];

    public function __construct(public readonly int $supplierId, public readonly int $projectId)
    {
        $this->invoiced = $this->returned = $this->paid = $this->beside = $this->advance = $this->short = BigDecimal::zero()->toScale(2);
    }

    /** The lines of a posted invoice, added up. Invoices come from the oldest to the newest. */
    public function bill(object $row): void
    {
        $this->amounts[$row->invoice_id ?? 0] = $amount = self::money($row->goods)->minus(self::money($row->discount))->plus(self::money($row->delivery));
        $this->invoiced = $this->invoiced->plus($amount);
        $this->beside = $this->beside->plus(self::money($row->delivery))->minus(self::money($row->discount));
    }

    /** Goods of this line went back and take off what was to be paid for them, their share of the discount included. The delivery was made and stays. */
    public function credit(object $line, BigDecimal $quantity): void
    {
        $goods = decimal($line->quantity)->multipliedBy(decimal($line->price))->toScale(2, RoundingMode::HalfUp);
        $share = fn (BigDecimal $of) => $of->multipliedBy($quantity)->dividedBy(decimal($line->quantity), 2, RoundingMode::HalfUp);
        $sum = $share($goods->minus(self::money($line->discount)));
        $this->beside = $this->beside->plus($share($goods)->minus($sum));
        $this->credits[$line->invoice_id ?? 0] = $sum->plus($this->credits[$line->invoice_id ?? 0] ?? 0);
        $this->returned = $this->returned->plus($sum);
    }

    /** Payments for one invoice, or advances less what came back of them, added up. */
    public function pay(object $row): void
    {
        $this->payments[$row->invoice_id ?? 0] = $amount = self::money($row->amount);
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
        $this->short = BigDecimal::max($free->negated(), 0);
        foreach ($this->left as $invoice => $left) {
            // Less than nothing is free when goods are taken over again after the money for them has come back. Then it is owed again, but for no invoice more than it was for.
            $part = BigDecimal::max(BigDecimal::min($left, $free), $left->minus($this->amounts[$invoice])->plus($this->credits[$invoice] ?? 0));
            $this->left[$invoice] = $left->minus($part)->toScale(2);
            $free = $free->minus($part);
        }
        $this->advance = $free->toScale(2);

        return $this;
    }

    public function debt(): BigDecimal
    {
        return BigDecimal::max($this->invoiced->minus($this->returned)->minus($this->paid), 0)->toScale(2);
    }

    /** @param list<int> $late the invoices whose last day has passed, see InvoiceRows::late() */
    public function overdue(array $late): BigDecimal
    {
        return Debts::sum(array_intersect_key($this->left, array_flip($late)));
    }
}
