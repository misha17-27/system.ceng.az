<?php

namespace App\Support\Money;

use App\Models\Expense;
use App\Models\Project;
use App\Support\Exact;
use App\Support\Supply\ItemStock;
use App\Support\Supply\Supply;
use Brick\Math\BigDecimal;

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

    /** @var array<string, SupplierDebt> what the debt is made of, see Debts::totals() */
    public readonly array $debts;

    /** @var ?array<string, ItemStock> */
    private ?array $materials = null;

    /** @var array<string, array{BigDecimal, int}> */
    private array $worth = [];

    /** @param ?array $sources where the material has come from, if the page has read that for all its projects together, see Supply::sourcesOf() */
    public function __construct(private readonly Project $project, private readonly ?array $sources = null)
    {
        $debts = collect($this->debts = Debts::totals([$project->id]));
        $paid = Debts::sum(Debts::paidExpenses([$project->id]));
        $this->invoiced = Debts::sum($debts->pluck('invoiced'));
        $this->advance = Debts::sum($debts->pluck('advance'));
        $this->expenses = decimal(Expense::toBase()->where('project_id', $project->id)->whereNull('cancelled_at')->select(Exact::sum('amount', 'amount'))->value('amount'))->toScale(2);
        $this->paid = Debts::sum($debts->pluck('paid'))->plus($paid);
        $this->owed = Debts::sum($debts->map->debt());
        $this->debt = $this->owed->plus($this->expenses)->minus($paid);
    }

    /** @return array<string, ItemStock> by position. It takes longer than all the sums above, and not everyone may see what the material costs */
    public function materials(): array
    {
        return $this->materials ??= Supply::stock($this->project->id, sources: $this->sources);
    }

    /**
     * @param  string  $what  usedValue or value, see ItemStock
     * @return array{BigDecimal, int} the sum of what is known and how many are not known, or only in part
     */
    private function worth(string $what): array
    {
        if (! isset($this->worth[$what])) {
            [$sum, $unknown] = [Debts::sum([]), 0];
            foreach ($this->materials() as $item) {
                $value = $item->{$what}();
                $sum = $sum->plus($value ?? 0);
                $unknown += $value === null || $value->isPositive() && $item->hasUnpriced() ? 1 : 0;
            }
            $this->worth[$what] = [$sum, $unknown];
        }

        return $this->worth[$what];
    }

    /** Material used up by approved reports. Null means that nothing of it is known yet, and that is not zero. */
    public function used(): ?BigDecimal
    {
        return $this->known('usedValue');
    }

    /** How many used materials have a delivery whose price is not known. Those with no known price at all are not in the sum. */
    public function usedUnknown(): int
    {
        return $this->worth('usedValue')[1];
    }

    /** Null as in used(). */
    public function cost(): ?BigDecimal
    {
        return $this->expenses->isZero() ? $this->used() : $this->expenses->plus($this->used() ?? 0);
    }

    /** Material on hand at the average price. Null as in used(). */
    public function stockValue(): ?BigDecimal
    {
        return $this->known('value');
    }

    /** @param string $what see worth() */
    private function known(string $what): ?BigDecimal
    {
        [$value, $unknown] = $this->worth($what);

        return $value->isZero() && $unknown ? null : $value;
    }

    public function stockUnknown(): int
    {
        return $this->worth('value')[1];
    }
}
