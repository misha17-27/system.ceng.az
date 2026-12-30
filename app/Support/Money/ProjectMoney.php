<?php

namespace App\Support\Money;

use App\Models\Project;
use App\Models\User;
use App\Support\Supply\ItemStock;
use App\Support\Supply\Supply;
use Brick\Math\BigDecimal;

/** The money of one project. These sums are about different things and are never added to each other. */
class ProjectMoney
{
    /** Where the money of a project goes. */
    public const PARTS = ['suppliers' => 'Təchizatçılar', 'performers' => 'Ustalar və texnika', 'expenses' => 'Əlavə xərclər'];

    /** Invoices of the project, their discount and delivery included. */
    public BigDecimal $invoiced;

    /** What has left the accounts for this project, advances included. */
    public BigDecimal $paid;

    /** Everything that is still owed: invoices, what masters have earned, and expenses. */
    public BigDecimal $debt;

    /** Invoices that are still to be paid. */
    public BigDecimal $owed;

    /** What suppliers have been paid ahead. */
    public BigDecimal $advance;

    public BigDecimal $expenses;

    /** @var array<string, object{paid: BigDecimal, debt: BigDecimal, advance: BigDecimal}> what "paid" and "debt" are made of, by the keys of PARTS. Not everybody may see all of it, see partsFor() */
    public readonly array $parts;

    /** @var array<string, SupplierDebt> what the debt is made of, see Debts::totals() */
    public readonly array $debts;

    /** What masters, crews and contractors have earned here, with the installation in the invoices, see Wages::of(). */
    public readonly object $wages;

    /** Whether there is anything between the company and a master here. */
    private readonly bool $hasPerformers;

    /** @var ?array<string, ItemStock> */
    private ?array $materials = null;

    /** @var array<string, array{BigDecimal, int}> */
    private array $worth = [];

    /**
     * @param  ?Sums  $sums  if there are other projects on the page, too
     * @param  ?array  $sources  where the material has come from, the same, see Supply::sourcesOf()
     */
    public function __construct(private readonly Project $project, ?Sums $sums = null, private readonly ?array $sources = null)
    {
        $sums ??= new Sums([$project->id]);
        ['debts' => $this->debts, 'expenses' => $this->expenses, 'paid' => $paid] = $sums->of($project->id);
        $this->wages = $sums->wages()->of($project->id);
        $this->hasPerformers = in_array($project->id, array_column($sums->wages()->debts, 'project'), true);
        $debts = collect($this->debts);
        $this->invoiced = Debts::sum($debts->pluck('invoiced'));
        $this->owed = Debts::sum($debts->map->debt());
        $this->advance = Debts::sum($debts->pluck('advance'));
        $this->parts = [
            'suppliers' => (object) ['paid' => Debts::sum($debts->pluck('paid')), 'debt' => $this->owed, 'advance' => $this->advance],
            'performers' => $this->wages,
            'expenses' => (object) ['paid' => $paid, 'debt' => $this->expenses->minus($paid), 'advance' => Debts::sum([])],
        ];
        $this->paid = Debts::sum(array_column($this->parts, 'paid'));
        $this->debt = Debts::sum(array_column($this->parts, 'debt'));
    }

    /** Whether something in these sums is closed to this person: whoever sees the invoices need not know what masters earn. Then no total may say it either, or it could be counted out of the others. */
    public function isClosedTo(User $user): bool
    {
        return $this->hasPerformers && ! $user->seesWages();
    }

    /** @return array<string, object{paid: BigDecimal, debt: BigDecimal, advance: BigDecimal}> what this person may see of $parts */
    public function partsFor(User $user): array
    {
        return $user->seesWages() ? $this->parts : array_diff_key($this->parts, ['performers' => true]);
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

    /** What was used up, what masters have earned, the installation in the invoices, and the expenses. A payment does not change it. Null as in used(). */
    public function cost(): ?BigDecimal
    {
        $work = $this->expenses->plus($this->wages->accrued)->plus($this->wages->montage);

        return $work->isZero() ? $this->used() : $work->plus($this->used() ?? 0);
    }

    /** Something of the cost is not known yet: the price of a material, or what somebody has earned, see App\Support\Labour\Undone. */
    public function isPart(): bool
    {
        return $this->usedUnknown() > 0 || $this->wages->isPart;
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
