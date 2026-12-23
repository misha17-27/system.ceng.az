<?php

namespace App\Support;

use App\Models\Expense;
use App\Models\Project;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;

/** The money of one project. These sums are about different things and are never added to each other. */
class ProjectMoney
{
    /** Invoices of the project, their discount and delivery included. */
    public BigDecimal $invoiced;

    /** What has left the accounts for this project, advances included. */
    public BigDecimal $paid;

    /** Invoices that are still to be paid. */
    public BigDecimal $owed;

    /** The same together with unpaid expenses. */
    public BigDecimal $debt;

    public BigDecimal $advance;

    public BigDecimal $expenses;

    /** Material used up by approved reports. */
    public BigDecimal $used;

    /** How many used materials have a delivery whose price is not known. Those with no known price at all are not in the sum. */
    public int $usedUnknown = 0;

    /** Material on hand at the average price. */
    public BigDecimal $stock;

    public int $stockUnknown = 0;

    public function __construct(Project $project)
    {
        $debts = collect(Debts::load([$project->id]));
        $spent = Expense::where('project_id', $project->id)->whereNull('cancelled_at')->pluck('amount', 'id');
        $paid = Debts::paidExpenses([$project->id]);
        $this->invoiced = Debts::sum($debts->pluck('invoiced'));
        $this->advance = Debts::sum($debts->pluck('advance'));
        $this->expenses = Debts::sum($spent);
        $this->paid = Debts::sum($debts->pluck('paid'))->plus(Debts::sum($paid));
        $this->owed = Debts::sum($debts->map->debt());
        $this->debt = $this->owed->plus($this->expenses)->minus(Debts::sum($paid));
        $stock = collect(Supply::stock($project->id));
        [$this->used, $this->usedUnknown] = self::known($stock, fn (ItemStock $item) => $item->usedValue());
        [$this->stock, $this->stockUnknown] = self::known($stock, fn (ItemStock $item) => $item->value());
    }

    /**
     * @param  Collection<string, ItemStock>  $stock
     * @return array{BigDecimal, int} the sum of what is known and how many are not known, or only in part
     */
    private static function known(Collection $stock, callable $value): array
    {
        $values = $stock->map($value);
        $unsure = $values->filter(fn (?BigDecimal $sum, string $ref) => $sum === null || ($sum->isPositive() && $stock[$ref]->hasUnpriced()));

        return [Debts::sum($values->whereNotNull()), $unsure->count()];
    }

    /** Null means that nothing of it is known yet, and that is not zero. */
    public function cost(): ?BigDecimal
    {
        $cost = $this->used->plus($this->expenses);

        return $cost->isZero() && $this->usedUnknown ? null : $cost;
    }

    public function stockValue(): ?BigDecimal
    {
        return $this->stock->isZero() && $this->stockUnknown ? null : $this->stock;
    }
}
