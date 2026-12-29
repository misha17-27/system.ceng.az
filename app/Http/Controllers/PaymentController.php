<?php

namespace App\Http\Controllers;

use App\Models\Invoice;
use App\Models\MoneyOperation;
use App\Models\Supplier;
use App\Rules\Amount;
use App\Support\Money\Cash;
use App\Support\Money\Debts;
use App\Support\Money\Money;
use App\Support\Text;
use Brick\Math\BigDecimal;
use Illuminate\Http\Request;

class PaymentController extends Controller
{
    /** Everything the lists tell about a payment. */
    public const FULL = ['supplier', 'performer', 'fromAccount', 'user', 'reversal.user', 'allocations.project', 'allocations.invoice', 'allocations.expense.category'];

    public function __construct(private Money $money) {}

    public function index(Request $request)
    {
        return view('payments.index', [
            'payments' => MoneyOperation::paymentsFor($request->user())->with(self::FULL)->orderByDesc('happened_on')->orderByDesc('id')->simplePaginate(self::PAGE, pageName: 'sehife')->withQueryString(),
            'mine' => $request->user()->visibleProjects()->pluck('projects.id')->all(),
        ]);
    }

    public function show(Request $request, int $id)
    {
        $payment = MoneyOperation::paymentsFor($request->user())->with(self::FULL)->findOrFail($id);

        return view('payments.show', ['payment' => $payment, 'mine' => $request->user()->visibleProjects()->pluck('projects.id')->all()]);
    }

    /** First whom to pay, then how much and for which invoices. */
    public function create(Request $request)
    {
        $projects = $request->user()->visibleProjects()->orderBy('code')->get();
        $invoice = Invoice::visibleTo($request->user())->where('status', 'posted')->find((int) $this->word($request, 'invoys'));
        $supplier = Supplier::find($invoice?->supplier_id ?? (int) $this->word($request, 'techizatci'));
        if ($supplier === null) {
            return $this->choose($request, $projects->modelKeys());
        }
        $debts = collect(Debts::totals($projects->modelKeys(), $supplier->id));
        $open = collect(Money::payable($supplier->id, $projects->modelKeys()));
        $chosen = $invoice ? $open->filter(fn (BigDecimal $left, string $key) => str_starts_with($key, "{$invoice->id}-")) : collect();

        return view('payments.create', [
            'supplier' => $supplier, 'accounts' => Cash::choices(), 'projects' => $projects, 'open' => $open, 'chosen' => $chosen,
            'invoices' => Invoice::findMany($open->keys()->map(fn (string $key) => (int) $key)->unique())->keyBy('id'),
            'debt' => Debts::sum($debts->map->debt()), 'advance' => Debts::sum($debts->pluck('advance')),
        ]);
    }

    private function choose(Request $request, array $projects)
    {
        $query = $this->word($request, 'q');
        $debts = collect(Debts::totals($projects))->groupBy('supplierId')->map(fn ($debts) => Debts::sum($debts->map->debt()));
        $suppliers = Supplier::orderBy('name')->orderBy('id')->get()->each(fn (Supplier $supplier) => $supplier->debt = $debts->get($supplier->id, BigDecimal::zero()));
        foreach (array_filter(explode(' ', Text::fold($query))) as $word) {
            $suppliers = $suppliers->filter(fn (Supplier $supplier) => str_contains(Text::fold("{$supplier->name} {$supplier->voen}"), $word));
        }

        // Those who are owed something come first.
        return view('payments.choose', ['suppliers' => $this->paged($suppliers->sortByDesc(fn (Supplier $supplier) => $supplier->debt->isPositive())), 'query' => $query]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'supplier_id' => 'required|integer|exists:suppliers,id',
            'account_id' => 'required|integer|exists:accounts,id',
            'amount' => ['required', new Amount(scale: 2)],
            'happened_on' => 'required|'.self::DAY.'|before_or_equal:today',
            'document' => 'nullable|string|max:100',
            'advance_project_id' => 'nullable|integer',
            'rows' => 'nullable|array', 'rows.*' => ['nullable', new Amount(allowZero: true, scale: 2)],
            'form_key' => 'required|uuid',
        ]);
        $rows = collect($data['rows'] ?? [])->map(fn (?string $typed) => $typed === null ? null : Amount::parse($typed))->filter(fn (?BigDecimal $part) => $part?->isPositive())->map(fn (BigDecimal $part) => (string) $part)->all();
        $payment = $this->money->paySupplier(Supplier::findOrFail($data['supplier_id']), $request->user(), [
            'from_account_id' => (int) $data['account_id'], 'amount' => (string) Amount::parse($data['amount']), 'happened_on' => $data['happened_on'], 'document' => $data['document'] ?? null, 'form_key' => $data['form_key'],
        ], $rows, isset($data['advance_project_id']) ? (int) $data['advance_project_id'] : null, $request->user()->visibleProjects()->get());

        return redirect()->route('payments.show', $payment->id)->with(self::told($payment, $this->money));
    }

    /** What the next page says about an operation that has just been written, or had been written before. */
    public static function told(MoneyOperation $operation, Money $money): array
    {
        return $operation->wasRecentlyCreated
            ? array_filter(['success' => 'Yazıldı.', 'warning' => $money->warning($operation)])
            : ['warning' => 'Bu əməliyyat artıq yazılıb, təkrar yazılmadı. Səhvdirsə, onu geri alın.'];
    }
}
