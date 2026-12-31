<?php

namespace App\Support\Money;

use App\Models\Expense;
use App\Support\Exact;
use App\Support\Supply\ItemStock;
use App\Support\Supply\Supply;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

/** What the money of a project is made of, read for all projects of a page at once, however many there are. See Overdue, which does the same for what is late. */
class Sums
{
    private ?array $found = null;

    private ?Wages $wages = null;

    private ?Wages $work = null;

    private ?array $materials = null;

    private ?Settled $settled = null;

    /** @var ?array{array<int, array<string, int>>, array<int, array<string, int>>} by project and position: which line it has become, and to which line it belongs */
    private ?array $extras = null;

    /** @var ?array<int, int> */
    private ?array $mains = null;

    /** @var array<int, list<object>> see expenses() */
    private array $expenses = [];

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

    /** The same for the cost alone: what is owed and what nobody has been paid for yet is not in it, see Wages. */
    public function work(): Wages
    {
        return $this->wages ?? $this->work ??= new Wages($this->projectIds, hasDebts: false, hasJobs: false);
    }

    /** @return array<string, ItemStock> by position, with what it has cost. It takes longer than all other sums, and not everyone may see it */
    public function materials(int $projectId): array
    {
        $this->materials ??= Supply::stocks($this->projectIds);

        return $this->materials[$projectId];
    }

    /** @return list<object{line: ?int, category: int, covers: ?string, amount: BigDecimal}> what was written as expenses, by the line of the estimate and the category */
    public function expenses(int $projectId): array
    {
        $this->found ??= $this->read();

        return $this->expenses[$projectId];
    }

    /** @return array<string, int> outside material that has become a line of the estimate (step 21), by its position: whoever adds up a line takes this with it */
    public function became(int $projectId): array
    {
        return $this->extras()[0][$projectId];
    }

    /** @return array<string, int> outside material that belongs to a line all the same, a detail of it, by its position */
    public function parents(int $projectId): array
    {
        return $this->extras()[1][$projectId];
    }

    private function extras(): array
    {
        if ($this->extras === null) {
            $this->extras = [array_fill_keys($this->projectIds, []), array_fill_keys($this->projectIds, [])];
            $rows = DB::table('extra_materials')->whereIntegerInRaw('project_id', $this->projectIds)->where(fn ($query) => $query->whereNotNull('line_id')->orWhereNotNull('parent_line_id'))->get(['id', 'project_id', 'line_id', 'parent_line_id']);
            foreach ($rows as $row) {
                $this->extras[$row->line_id === null ? 1 : 0][$row->project_id]["e{$row->id}"] = $row->line_id ?? $row->parent_line_id;
            }
        }

        return $this->extras;
    }

    /** @return array<int, int> lines that go on at another price (step 21), each with the first of its family */
    public function mains(): array
    {
        if ($this->mains === null) {
            $this->mains = [];
            $rows = DB::table('change_lines')->join('changes', 'changes.id', '=', 'change_lines.change_id')->whereIntegerInRaw('changes.project_id', $this->projectIds)->whereNotNull('from_line_id')->whereNotNull('estimate_line_id')
                ->orderBy('change_lines.id')->get(['from_line_id', 'estimate_line_id']);
            foreach ($rows as $row) {
                $this->mains[$row->estimate_line_id] = $this->mains[$row->from_line_id] ?? $row->from_line_id;
            }
        }

        return $this->mains;
    }

    /** The contract and the money of the customer. @return object see Settled::of() */
    public function settled(int $projectId): object
    {
        $this->settled ??= new Settled($this->projectIds);

        return $this->settled->of($projectId);
    }

    private function read(): array
    {
        $found = array_fill_keys($this->projectIds, ['debts' => [], 'expenses' => Debts::sum([]), 'paid' => Debts::sum([])]);
        foreach (Debts::totals($this->projectIds) as $key => $debt) {
            $found[$debt->projectId]['debts'][$key] = $debt;
        }
        $this->expenses = array_fill_keys($this->projectIds, []);
        $rows = Expense::toBase()->join('expense_categories', 'expense_categories.id', '=', 'category_id')->whereIntegerInRaw('project_id', $this->projectIds)->whereNull('cancelled_at')
            ->groupBy('project_id', 'estimate_line_id', 'category_id', 'covers')->get(['project_id', 'estimate_line_id', 'category_id', 'covers', Exact::sum('amount', 'amount')]);
        foreach ($rows as $row) {
            $this->expenses[$row->project_id][] = (object) ['line' => $row->estimate_line_id, 'category' => $row->category_id, 'covers' => $row->covers, 'amount' => $amount = decimal($row->amount)->toScale(2)];
            $found[$row->project_id]['expenses'] = $found[$row->project_id]['expenses']->plus($amount);
        }
        foreach (Debts::expensesPaid($this->projectIds) as $project => $paid) {
            $found[$project]['paid'] = $paid;
        }

        return $found;
    }
}
