<?php

namespace App\Support\Money;

use App\Models\Expense;
use App\Support\Exact;
use Brick\Math\BigDecimal;

/** What the money of a project is made of, read for all projects of a page at once, however many there are. See Overdue, which does the same for what is late. */
class Sums
{
    private ?array $found = null;

    private ?Wages $wages = null;

    /** @param list<int> $projectIds */
    public function __construct(private readonly array $projectIds) {}

    /** @return array{debts: array<string, SupplierDebt>, expenses: BigDecimal, paid: BigDecimal} the debts to suppliers, see Debts::totals(), the expenses, and what was paid for them */
    public function of(int $projectId): array
    {
        $this->found ??= $this->read();

        return $this->found[$projectId];
    }

    /** What masters, crews and contractors have earned and been paid. */
    public function wages(): Wages
    {
        return $this->wages ??= new Wages($this->projectIds);
    }

    private function read(): array
    {
        $found = array_fill_keys($this->projectIds, ['debts' => [], 'expenses' => Debts::sum([]), 'paid' => Debts::sum([])]);
        foreach (Debts::totals($this->projectIds) as $key => $debt) {
            $found[$debt->projectId]['debts'][$key] = $debt;
        }
        foreach (Expense::toBase()->whereIntegerInRaw('project_id', $this->projectIds)->whereNull('cancelled_at')->groupBy('project_id')->get(['project_id', Exact::sum('amount', 'amount')]) as $row) {
            $found[$row->project_id]['expenses'] = decimal($row->amount)->toScale(2);
        }
        foreach (Debts::expensesPaid($this->projectIds) as $project => $paid) {
            $found[$project]['paid'] = $paid;
        }

        return $found;
    }
}
