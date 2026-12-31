<?php

namespace App\Support\Control;

use App\Models\Approval;
use App\Models\Change;
use App\Models\Deal;
use App\Models\Estimate;
use App\Models\EstimateLine;
use App\Models\Expense;
use App\Models\ExtraMaterial;
use App\Models\Invoice;
use App\Models\MoneyOperation;
use App\Models\PaymentAllocation;
use App\Models\Performer;
use App\Models\Preparation;
use App\Models\Project;
use App\Models\PurchaseOrder;
use App\Models\Site;
use App\Models\Task;
use App\Support\Estimate\Totals;
use App\Support\Money\Debts;
use App\Support\Money\ProjectMoney;
use App\Support\Money\Sums;
use App\Support\Report\Progress;
use App\Support\Schedule\Warning;
use App\Support\Schedule\Warnings;
use App\Support\Supply\Handed;
use App\Support\Supply\Items;
use App\Support\Supply\ItemStock;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** One project on the director's panel: seven figures, and the operations each of them is made of. */
class Panel
{
    /** Address => name */
    public const FIGURES = [
        'icra' => 'İcra', 'smeta' => 'Smetalar', 'maya' => 'Faktiki maya dəyəri', 'odenilib' => 'Ödənilib',
        'borc' => 'Borc', 'daxilolma' => 'Sifarişçidən gəlib', 'gecikme' => 'Gecikmələr',
    ];

    /** @var ?Collection<int, object> see Totals::parts() */
    private ?Collection $parts = null;

    private ?Progress $progress = null;

    private ?ProjectMoney $money = null;

    /** @var ?Collection<int, EstimateLine|ExtraMaterial> see used() */
    private ?Collection $used = null;

    /** @var ?Collection<int, array{title: string, hint: string, url: string}> */
    private ?Collection $late = null;

    private readonly Overdue $overdue;

    private readonly Sums $sums;

    /**
     * Everything is counted when it is asked for: whoever opens one figure does not wait for the other six.
     *
     * @param  ?Overdue  $overdue  if there are other projects on the page, too
     * @param  ?Sums  $sums  the same for the money
     * @param  ?array  $sources  the same for the goods, see Supply::sourcesOf()
     */
    public function __construct(public readonly Project $project, ?Overdue $overdue = null, ?Sums $sums = null, private readonly ?array $sources = null)
    {
        $this->overdue = $overdue ?? new Overdue([$project->id]);
        $this->sums = $sums ?? new Sums([$project->id]);
    }

    private function parts(): Collection
    {
        return $this->parts ??= Totals::parts([$this->project->id]);
    }

    public function progress(): Progress
    {
        return $this->progress ??= new Progress($this->project, Totals::sum($this->parts()));
    }

    public function money(): ProjectMoney
    {
        return $this->money ??= new ProjectMoney($this->project, $this->sums, $this->sources);
    }

    /** What should have happened already. */
    private function late(): Collection
    {
        return $this->late ??= $this->lateThings();
    }

    /** @return BigDecimal|int|null null: not known */
    public function figure(string $what): BigDecimal|int|null
    {
        return match ($what) {
            'icra' => $this->progress()->percent(),
            'smeta' => Totals::sum($this->parts())->sale,
            'maya' => $this->money()->cost(),
            'odenilib' => $this->money()->paid,
            'borc' => $this->money()->debt,
            'daxilolma' => Debts::sum(self::incomes($this->project)->pluck('amount')),
            'gecikme' => $this->late()->count(),
        };
    }

    /**
     * What the figure is made of. The values add up to it; of the percent, to the work done in money.
     * There may be thousands of rows, and a page shows a few of them: what takes long to write is written when it is shown. Payments have only their value until then, see shown().
     *
     * @return Collection<int, array{title: string, hint: string|callable(): string, url: ?string, value?: ?BigDecimal, links?: callable(): array<string, string>}>
     */
    public function behind(string $what): Collection
    {
        return match ($what) {
            'icra' => $this->doneWork(),
            'smeta' => $this->estimateRows(),
            'maya' => $this->usedMaterial()->concat($this->earned())->concat($this->montage())->concat($this->expenses()),
            'odenilib' => $this->payments(),
            'borc' => $this->unpaidInvoices()->concat($this->unpaidWages())->concat($this->unpaidExpenses()),
            'daxilolma' => self::incomes($this->project)->with('toAccount')->get()->toBase()->map(fn (MoneyOperation $income) => [
                'title' => $income->title(), 'hint' => self::hint($income->happened_on->format('d.m.Y'), $income->toAccount->name, $income->document), 'url' => route('cash', ['hesab' => $income->to_account_id]).'#emeliyyatlar', 'value' => BigDecimal::of($income->amount),
            ]),
            'gecikme' => $this->late(),
        };
    }

    private static function hint(?string ...$parts): string
    {
        return implode(', ', array_filter($parts, filled(...)));
    }

    /** @return Builder<MoneyOperation> what the customer has paid and was not turned back */
    public static function incomes(Project $project): Builder
    {
        return MoneyOperation::where('kind', 'customer_income')->where('project_id', $project->id)->whereNull('reverses_id')->whereDoesntHave('reversal')->orderByDesc('happened_on')->orderByDesc('id');
    }

    private function estimateRows(): Collection
    {
        $parts = $this->parts()->groupBy('estimate_id');

        return $this->project->estimates()->get()->toBase()->map(function (Estimate $estimate) use ($parts) {
            $total = Totals::sum($parts->get($estimate->id, []));

            return ['title' => "Smeta {$estimate->number}", 'hint' => self::hint($estimate->dated_on?->format('d.m.Y'), "{$total->count} mövqe", $estimate->vat), 'url' => route('estimates.show', $estimate->id), 'value' => $total->sale];
        });
    }

    private function doneWork(): Collection
    {
        $done = $reports = [];
        $works = DB::table('report_works')->join('daily_reports', 'daily_reports.id', '=', 'report_works.report_id')->where('project_id', $this->project->id)->where('daily_reports.status', 'approved')
            ->whereNotExists(fn ($query) => $query->from('daily_reports as newer')->whereColumn('newer.corrects_id', 'daily_reports.id')->where('newer.status', 'approved'))
            ->orderBy('work_date')->orderBy('daily_reports.id')->get(['daily_reports.id', 'work_date', 'estimate_line_id', 'quantity', 'extra_quantity']);
        foreach ($works as $row) {
            $row->volume = decimal($row->quantity)->plus(decimal($row->extra_quantity));
            $done[$row->estimate_line_id] = $row->volume->plus($done[$row->estimate_line_id] ?? 0);
            $reports[$row->estimate_line_id][] = $row;
        }

        return collect(EstimateLine::ofProject($this->project, array_keys($done)))->reject(fn (EstimateLine $line) => $line->isRemoved())->values()->map(fn (EstimateLine $line) => [
            'title' => "{$line->code()} {$line->name}", 'url' => null, 'value' => $line->saleOf(BigDecimal::min($done[$line->id], $line->plan())),
            'hint' => fn () => self::hint('görülüb: '.qty($done[$line->id]).' '.$line->unit, 'smetada: '.qty($line->quantity)." {$line->unit}", 'qiymət: '.price($line->sale_price)),
            'links' => fn () => collect($reports[$line->id])->mapWithKeys(fn (object $row) => [route('reports.show', $row->id) => date('d.m.Y', strtotime($row->work_date)).': '.qty($row->volume)])->all(),
        ]);
    }

    /** @return Collection<int, EstimateLine|ExtraMaterial> what something of the company's has been used up of */
    private function used(): Collection
    {
        return $this->used ??= Items::many($this->project, array_keys(array_filter($this->money()->materials(), fn (ItemStock $stock) => ! $stock->used('company')->isZero())))->toBase()->values();
    }

    private function usedMaterial(): Collection
    {
        $stock = $this->money()->materials();

        return $this->used()->map(function ($item) use ($stock) {
            $here = $stock[$item->ref()];

            return [
                'title' => "{$item->code()} {$item->name}", 'url' => route('stock.item', [$this->project->id, $item->ref()]), 'value' => $here->usedValue(),
                'hint' => fn () => self::hint('işlədilib: '.qty($here->used('company'))." {$item->unit}", $here->averagePrice() ? 'orta alış qiyməti: '.azn($here->averagePrice()).($here->hasUnpriced() ? ' (bəzi qəbulların qiyməti məlum deyil)' : '') : null),
            ];
        });
    }

    /**
     * What the used material has cost in every building: general material where it was used up, any other in the building of its own position. All together it is ProjectMoney::used().
     *
     * @return Collection<int, array{name: string, value: ?BigDecimal, isPartial: bool}> null: not one price is known, and that is not zero
     */
    public function buildings(): Collection
    {
        [$stock, $sums, $unknown] = [$this->money()->materials(), [], []];
        $general = $this->used()->filter(fn (EstimateLine|ExtraMaterial $item) => $item->site->isGeneral())->mapWithKeys(fn (EstimateLine|ExtraMaterial $item) => [$item->ref() => $stock[$item->ref()]])->all();
        $handed = Handed::usedIn($this->project->id, $general);
        foreach ($this->used() as $item) {
            [$ref, $here] = [$item->ref(), $stock[$item->ref()]];
            foreach (isset($handed[$ref]) ? $handed[$ref]->costs() : [$item->site_id => $here->usedValue()] as $site => $cost) {
                $sums[$site] = $cost === null ? $sums[$site] ?? null : $cost->plus($sums[$site] ?? 0);
                $unknown[$site] = ($unknown[$site] ?? false) || $cost === null || $cost->isPositive() && $here->hasUnpriced();
            }
        }

        return collect([...$this->project->sites->all(), null])->filter(fn (?Site $site) => array_key_exists($site->id ?? 0, $sums))->values()->map(fn (?Site $site) => [
            'name' => $site->name ?? 'Binası bilinmir', 'value' => $sums[$site->id ?? 0], 'isPartial' => $unknown[$site->id ?? 0],
        ]);
    }

    /**
     * What masters, crews and contractors have earned, by their terms. What stands in an invoice already is taken off, and it is among the invoices.
     */
    private function earned(): Collection
    {
        $earned = array_filter($this->sums->wages()->deals, fn (object $deal) => $deal->project_id === $this->project->id && $deal->counted->isPositive());

        return Deal::with(Deal::NAMED)->orderBy('id')->findMany(array_keys($earned))->toBase()->map(fn (Deal $deal) => [
            'title' => $deal->said(), 'url' => route('deals.show', $deal->id), 'value' => $earned[$deal->id]->counted,
            'hint' => self::hint($deal->kindName(), ...$earned[$deal->id]->deducted->isPositive() ? ['hesablanıb: '.azn($earned[$deal->id]->accrued), 'invoysdadır: '.azn($earned[$deal->id]->deducted)] : []),
        ]);
    }

    /** What suppliers have installed, out of their invoices. The price of the goods beside it is counted when they are used up. */
    private function montage(): Collection
    {
        $rows = collect($this->sums->wages()->montage)->filter(fn (object $row) => $row->project_id === $this->project->id && $row->amount?->isPositive());
        if ($rows->isEmpty()) {
            return $rows;
        }
        [$invoices, $lines] = [Invoice::with('supplier')->findMany($rows->pluck('invoice_id')->unique()), EstimateLine::ofProject($this->project, $rows->pluck('line')->filter()->unique()->all())];

        return $rows->map(function (object $row) use ($invoices, $lines) {
            [$invoice, $line] = [$invoices->find($row->invoice_id), $lines[$row->line] ?? null];

            return [
                'title' => "{$invoice->title()}, {$invoice->supplier->name}", 'url' => route('invoices.show', $invoice->id), 'value' => $row->amount,
                'hint' => 'montaj'.($line === null ? '' : ': '.self::hint("{$line->code()} {$line->name}", $row->volume->isPositive() ? qty($row->volume)." {$line->unit}" : null)),
            ];
        })->values();
    }

    /** @param ?array<int, BigDecimal> $left only these, and what is left to pay for them; null: all of them, whole */
    private function expenses(?array $left = null): Collection
    {
        return Expense::with('category')->where('project_id', $this->project->id)->whereNull('cancelled_at')->when($left !== null, fn (Builder $query) => $query->whereIntegerInRaw('id', array_keys($left)))
            ->orderByDesc('spent_on')->orderByDesc('id')->get()->toBase()->map(fn (Expense $expense) => [
                'title' => "{$expense->title()}, {$expense->category->name}", 'hint' => self::hint($expense->spent_on->format('d.m.Y'), $expense->payee), 'url' => route('expenses.show', $expense->id), 'value' => $left[$expense->id] ?? BigDecimal::of($expense->amount),
            ]);
    }

    /** @return Collection<int, array{part: int, value: BigDecimal}> the last one first. What a supplier has given back is no payment of ours and takes off what was paid */
    private function payments(): Collection
    {
        return DB::table('payment_allocations')->join('money_operations', 'money_operations.id', '=', 'payment_allocations.operation_id')->where('payment_allocations.project_id', $this->project->id)
            ->whereNotExists(fn ($query) => $query->from('money_operations as back')->whereColumn('back.reverses_id', 'money_operations.id'))
            ->orderByDesc('money_operations.happened_on')->orderByDesc('payment_allocations.id')->get(['payment_allocations.id', 'payment_allocations.amount', 'money_operations.kind'])->map(function (object $row): array {
                $amount = decimal($row->amount)->toScale(2);

                return ['part' => (int) $row->id, 'value' => in_array($row->kind, MoneyOperation::PAYMENTS, true) ? $amount : $amount->negated()];
            });
    }

    /**
     * The rows of behind() that stand on a page, with everything that is said of them.
     *
     * @param  Collection<int, array>  $rows
     */
    public function shown(string $what, Collection $rows): Collection
    {
        if ($what !== 'odenilib') {
            return $rows;
        }
        $parts = PaymentAllocation::with(['operation.supplier', 'operation.performer', 'invoice', 'expense.category'])->findMany($rows->pluck('part'))->keyBy('id');

        return $rows->map(function (array $row) use ($parts): array {
            $part = $parts[$row['part']];

            return [
                'title' => self::hint($part->operation->title(), $part->operation->supplier?->name ?? $part->operation->performer?->name ?? $part->expense?->payee),
                'hint' => self::hint($part->operation->happened_on->format('d.m.Y'), match (true) {
                    $part->invoice !== null => $part->invoice->title(),
                    $part->expense !== null => "{$part->expense->title()}, {$part->expense->category->name}",
                    default => $part->operation->performer === null ? 'Avans' : $part->operation->purposeName(),
                }),
                'url' => $part->operation->isPayment() ? route('payments.show', $part->operation_id) : route('cash', ['hesab' => $part->operation->to_account_id]).'#emeliyyatlar',
                'value' => $row['value'],
            ];
        });
    }

    /** @return Collection<int, array{invoice: Invoice, left: BigDecimal}> the oldest first */
    private function unpaid(): Collection
    {
        $left = [];
        foreach (Debts::open($this->money()->debts) as $debt) {
            $left += array_filter($debt->left, fn (BigDecimal $left) => $left->isPositive());
        }

        return Invoice::with('supplier')->orderBy('dated_on')->orderBy('id')->findMany(array_keys($left))->toBase()->map(fn (Invoice $invoice) => ['invoice' => $invoice, 'left' => $left[$invoice->id]]);
    }

    private function unpaidInvoices(): Collection
    {
        return $this->unpaid()->map(fn (array $row) => [
            'title' => "{$row['invoice']->title()}, {$row['invoice']->supplier->name}", 'url' => route('invoices.show', $row['invoice']->id), 'value' => $row['left'],
            'hint' => self::hint($row['invoice']->dated_on->format('d.m.Y'), $row['invoice']->due_on ? 'son ödəniş: '.$row['invoice']->due_on->format('d.m.Y') : null),
        ]);
    }

    /** Every master apart: what one of them has been paid ahead does not cover the debt to another. */
    private function unpaidWages(): Collection
    {
        $debts = collect($this->sums->wages()->debts)->filter(fn (object $debt) => $debt->project === $this->project->id && $debt->debt->isPositive())->keyBy('performer');

        return Performer::orderBy('name')->orderBy('id')->findMany($debts->keys())->toBase()->map(fn (Performer $performer) => [
            'title' => $performer->name, 'url' => route('performers.show', $performer->id), 'value' => $debts[$performer->id]->debt,
            'hint' => self::hint('hesablanıb: '.azn($debts[$performer->id]->accrued), $debts[$performer->id]->deducted->isPositive() ? 'invoysdadır: '.azn($debts[$performer->id]->deducted) : null, $debts[$performer->id]->paid->isPositive() ? 'ödənilib: '.azn($debts[$performer->id]->paid) : null),
        ]);
    }

    private function unpaidExpenses(): Collection
    {
        $paid = Debts::paidExpenses([$this->project->id]);
        $left = Expense::toBase()->where('project_id', $this->project->id)->whereNull('cancelled_at')->pluck('amount', 'id')->map(fn (string|int|float $amount, int $id) => decimal($amount)->toScale(2)->minus($paid[$id] ?? 0))->filter->isPositive()->all();

        return $left === [] ? collect() : $this->expenses($left);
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
        $warnings = Warnings::of($this->project, tasks: $this->overdue->works($this->project));

        return collect($ends?->isBefore(today()) && $this->project->status !== 'handed' ? [$row('Layihənin bitmə tarixi keçib', 'Bitməli idi', $ends, route('projects.show', $this->project->id))] : [])
            ->concat($this->overdue->tasks($this->project)->map(fn (Task $task) => $row("Tapşırıq: {$task->title}, {$task->assignee->full_name}", 'Son tarix', $task->due_on, route('tasks.show', $task->id))))
            ->concat($this->overdue->preparations($this->project)->map(fn (Preparation $work) => $row("Hazırlıq: {$work->title}, {$work->responsible->full_name}", 'Hazır olmalı idi', $work->planned_on, route('preparations.show', $work->id))))
            ->concat($warnings->late()->map(fn (Warning $warning) => ['title' => "İş: {$warning->title}, {$warning->work->task->responsible->full_name}", 'hint' => $warning->risk, 'url' => route('schedule.show', $warning->work->task->id)]))
            ->concat($warnings->purchases()->where('isProblem', true)->map(fn (Warning $warning) => ['title' => "Material: {$warning->title}", 'hint' => $warning->risk, 'url' => route('schedule', [$this->project->id, 'gorunus' => 'materiallar'])]))
            ->concat($invoices)
            ->concat($this->overdue->approvals($this->project)->map(fn (Approval $approval) => $row("{$approval->title()}: {$approval->name()}", 'Sifarişçi cavab verməli idi', $approval->decide_by, route('approvals.show', $approval->id))))
            ->concat($this->overdue->changes($this->project)->map(fn (Change $change) => $row("{$change->title()}: ".Str::limit($change->what, 100), 'Sifarişçi cavab verməli idi', $change->lastSheet()->answer_by, route('changes.show', $change->id))))
            ->concat($this->overdue->orders($this->project)->map(fn (PurchaseOrder $order) => $row("{$order->title()}, {$order->supplier->name}", 'Material gəlməli idi', $order->expected_on, route('orders.show', $order->id))))
            ->values();
    }
}
