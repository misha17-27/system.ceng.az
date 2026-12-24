<?php

namespace App\Support;

use App\Models\Estimate;
use App\Models\EstimateLine;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\MoneyOperation;
use App\Models\PaymentAllocation;
use App\Models\Preparation;
use App\Models\Project;
use App\Models\PurchaseOrder;
use App\Models\Task;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** One project on the director's panel: seven figures, and the operations each of them is made of. */
class Panel
{
    /** Address => name */
    public const FIGURES = [
        'icra' => 'İcra', 'smeta' => 'Smetalar', 'maya' => 'Faktiki maya dəyəri', 'odenilib' => 'Ödənilib',
        'borc' => 'Təchizatçılara borc', 'daxilolma' => 'Sifarişçidən gəlib', 'gecikme' => 'Gecikmələr',
    ];

    public readonly Totals $estimates;

    public readonly Progress $progress;

    public readonly ProjectMoney $money;

    public readonly BigDecimal $income;

    /** @var Collection<int, array{title: string, hint: string, url: string}> what should have happened already */
    public readonly Collection $late;

    public function __construct(public readonly Project $project)
    {
        $this->estimates = Totals::of($project);
        $this->progress = new Progress($project, $this->estimates);
        $this->money = new ProjectMoney($project);
        $this->income = Debts::sum(self::incomes($project)->pluck('amount'));
        $this->late = $this->lateThings();
    }

    /** @return BigDecimal|int|null null: not known */
    public function figure(string $what): BigDecimal|int|null
    {
        return match ($what) {
            'icra' => $this->progress->percent(),
            'smeta' => $this->estimates->sale,
            'maya' => $this->money->cost(),
            'odenilib' => $this->money->paid,
            'borc' => $this->money->owed,
            'daxilolma' => $this->income,
            'gecikme' => $this->late->count(),
        };
    }

    /**
     * What the figure is made of. The values add up to it; of the percent, to the work done in money.
     *
     * @return Collection<int, array{title: string, hint: string, url: ?string, value?: ?BigDecimal, links?: array<string, string>}>
     */
    public function behind(string $what): Collection
    {
        return match ($what) {
            'icra' => $this->doneWork(),
            'smeta' => $this->estimateRows(),
            'maya' => $this->usedMaterial()->concat($this->expenses()),
            'odenilib' => $this->payments(),
            'borc' => $this->debts(),
            'daxilolma' => self::incomes($this->project)->map(fn (MoneyOperation $income) => [
                'title' => $income->title(), 'hint' => self::hint($income->happened_on->format('d.m.Y'), $income->toAccount->name, $income->document), 'url' => route('cash', ['hesab' => $income->to_account_id]).'#emeliyyatlar', 'value' => BigDecimal::of($income->amount),
            ]),
            'gecikme' => $this->late,
        };
    }

    private static function hint(?string ...$parts): string
    {
        return implode(', ', array_filter($parts, filled(...)));
    }

    /** @return Collection<int, MoneyOperation> what the customer has paid and was not turned back */
    public static function incomes(Project $project): Collection
    {
        return MoneyOperation::with('toAccount')->where('kind', 'customer_income')->where('project_id', $project->id)->whereNull('reverses_id')->whereDoesntHave('reversal')->orderByDesc('happened_on')->orderByDesc('id')->get()->toBase();
    }

    private function estimateRows(): Collection
    {
        $parts = Totals::parts([$this->project->id])->groupBy('estimate_id');

        return $this->project->estimates()->get()->toBase()->map(function (Estimate $estimate) use ($parts) {
            $total = Totals::sum($parts->get($estimate->id, []));

            return ['title' => "Smeta {$estimate->number}", 'hint' => self::hint($estimate->dated_on?->format('d.m.Y'), "{$total->count} mövqe", $estimate->vat), 'url' => route('estimates.show', $estimate->id), 'value' => $total->sale];
        });
    }

    private function doneWork(): Collection
    {
        $reports = DB::table('report_works')->join('daily_reports', 'daily_reports.id', '=', 'report_works.report_id')->where('project_id', $this->project->id)->where('daily_reports.status', 'approved')
            ->whereNotExists(fn ($query) => $query->from('daily_reports as newer')->whereColumn('newer.corrects_id', 'daily_reports.id')->where('newer.status', 'approved'))
            ->orderBy('work_date')->orderBy('daily_reports.id')->get(['daily_reports.id', 'work_date', 'estimate_line_id', 'quantity', 'extra_quantity'])->groupBy('estimate_line_id');

        return EstimateLine::with(['site', 'estimate'])->whereNull('removed_in')->findMany($reports->keys())->sortBy(['estimate_id', 'position'])->toBase()->values()->map(function (EstimateLine $line) use ($reports) {
            $volumes = $reports[$line->id]->mapWithKeys(fn (object $row) => [$row->id => decimal($row->quantity)->plus(decimal($row->extra_quantity))]);
            $done = $volumes->reduce(fn (BigDecimal $sum, BigDecimal $volume) => $sum->plus($volume), BigDecimal::zero());
            $counted = BigDecimal::min($done, $line->quantity);

            return [
                'title' => "{$line->code()} {$line->name}", 'url' => null, 'value' => $line->saleOf($counted),
                'hint' => self::hint('görülüb: '.qty($done).' '.$line->unit, 'smetada: '.qty($line->quantity)." {$line->unit}", 'qiymət: '.price($line->sale_price)),
                'links' => $reports[$line->id]->mapWithKeys(fn (object $row) => [route('reports.show', $row->id) => date('d.m.Y', strtotime($row->work_date)).': '.qty($volumes[$row->id])])->all(),
            ];
        });
    }

    private function usedMaterial(): Collection
    {
        $stock = array_filter(Supply::stock($this->project->id), fn (ItemStock $stock) => ! $stock->used('company')->isZero());

        return Items::many($this->project, array_keys($stock))->toBase()->values()->map(function ($item) use ($stock) {
            $here = $stock[$item->ref()];

            return [
                'title' => "{$item->code()} {$item->name}", 'url' => route('stock.item', [$this->project->id, $item->ref()]), 'value' => $here->usedValue(),
                'hint' => self::hint('işlədilib: '.qty($here->used('company'))." {$item->unit}", $here->averagePrice() ? 'orta alış qiyməti: '.azn($here->averagePrice()).($here->hasUnpriced() ? ' (bəzi qəbulların qiyməti məlum deyil)' : '') : null),
            ];
        });
    }

    private function expenses(): Collection
    {
        return Expense::with('category')->where('project_id', $this->project->id)->whereNull('cancelled_at')->orderByDesc('spent_on')->orderByDesc('id')->get()->toBase()->map(fn (Expense $expense) => [
            'title' => "{$expense->title()}, {$expense->category->name}", 'hint' => self::hint($expense->spent_on->format('d.m.Y'), $expense->payee), 'url' => route('expenses.show', $expense->id), 'value' => BigDecimal::of($expense->amount),
        ]);
    }

    private function payments(): Collection
    {
        return PaymentAllocation::with(['operation.supplier', 'invoice', 'expense.category'])->where('project_id', $this->project->id)->whereHas('operation', fn ($query) => $query->whereDoesntHave('reversal'))
            ->get()->toBase()->sortByDesc(fn (PaymentAllocation $part) => [$part->operation->happened_on->format('Y-m-d'), $part->id])->values()->map(fn (PaymentAllocation $part) => [
                'title' => self::hint($part->operation->title(), $part->operation->supplier?->name ?? $part->expense?->payee),
                'hint' => self::hint($part->operation->happened_on->format('d.m.Y'), $part->invoice?->title() ?? ($part->expense ? "{$part->expense->title()}, {$part->expense->category->name}" : 'Avans')),
                'url' => route('payments.show', $part->operation_id), 'value' => BigDecimal::of($part->amount),
            ]);
    }

    /** @return Collection<int, array{invoice: Invoice, left: BigDecimal}> the oldest first */
    private function unpaid(): Collection
    {
        $left = [];
        foreach (Debts::load([$this->project->id]) as $debt) {
            $left += array_filter($debt->left, fn (BigDecimal $left) => $left->isPositive());
        }

        return Invoice::with('supplier')->orderBy('dated_on')->orderBy('id')->findMany(array_keys($left))->toBase()->map(fn (Invoice $invoice) => ['invoice' => $invoice, 'left' => $left[$invoice->id]]);
    }

    private function debts(): Collection
    {
        return $this->unpaid()->map(fn (array $row) => [
            'title' => "{$row['invoice']->title()}, {$row['invoice']->supplier->name}", 'url' => route('invoices.show', $row['invoice']->id), 'value' => $row['left'],
            'hint' => self::hint($row['invoice']->dated_on->format('d.m.Y'), $row['invoice']->due_on ? 'son ödəniş: '.$row['invoice']->due_on->format('d.m.Y') : null),
        ]);
    }

    /** Debts are paid in a closed project too. The rest is over there. */
    private function lateThings(): Collection
    {
        $row = fn (string $title, string $what, $day, string $url) => ['title' => $title, 'hint' => "{$what}: {$day->format('d.m.Y')}", 'url' => $url];
        $invoices = $this->unpaid()->filter(fn (array $row) => $row['invoice']->due_on?->isBefore(today()))->map(fn (array $one) => $row("{$one['invoice']->title()}, {$one['invoice']->supplier->name}", 'Ödəniş vaxtı keçib', $one['invoice']->due_on, route('invoices.show', $one['invoice']->id)));
        if ($this->project->isClosed()) {
            return $invoices->values();
        }
        $ends = $this->project->ends_on;
        $warnings = Warnings::of($this->project);

        return collect($ends?->isBefore(today()) && $this->project->status !== 'handed' ? [$row('Layihənin bitmə tarixi keçib', 'Bitməli idi', $ends, route('projects.show', $this->project->id))] : [])
            ->concat(Task::where('project_id', $this->project->id)->late()->with('assignee')->orderBy('due_on')->orderBy('id')->get()->map(fn (Task $task) => $row("Tapşırıq: {$task->title}, {$task->assignee->full_name}", 'Son tarix', $task->due_on, route('tasks.show', $task->id))))
            ->concat(Preparation::where('project_id', $this->project->id)->late()->with('responsible')->orderBy('planned_on')->orderBy('id')->get()->map(fn (Preparation $work) => $row("Hazırlıq: {$work->title}, {$work->responsible->full_name}", 'Hazır olmalı idi', $work->planned_on, route('preparations.show', $work->id))))
            ->concat($warnings->works()->filter(fn (Warning $warning) => $warning->work->isLate())->map(fn (Warning $warning) => ['title' => "İş: {$warning->title}, {$warning->work->task->responsible->full_name}", 'hint' => $warning->risk, 'url' => route('schedule.show', $warning->work->task->id)]))
            ->concat($warnings->purchases()->where('isProblem', true)->map(fn (Warning $warning) => ['title' => "Material: {$warning->title}", 'hint' => $warning->risk, 'url' => route('schedule', [$this->project->id, 'gorunus' => 'materiallar'])]))
            ->concat($invoices)
            ->concat(PurchaseOrder::where('project_id', $this->project->id)->whereIn('status', PurchaseOrder::OPEN)->whereDate('expected_on', '<', today())->with('supplier')->orderBy('expected_on')->orderBy('id')->get()
                ->map(fn (PurchaseOrder $order) => $row("{$order->title()}, {$order->supplier->name}", 'Material gəlməli idi', $order->expected_on, route('orders.show', $order->id))))
            ->values();
    }
}
