<?php

namespace App\Http\Controllers;

use App\Models\Attachment;
use App\Models\Deal;
use App\Models\Invoice;
use App\Models\MoneyOperation;
use App\Models\Performer;
use App\Models\Project;
use App\Models\Supplier;
use App\Rules\Amount;
use App\Support\Labour\Performers;
use App\Support\Money\Cash;
use App\Support\Money\Debts;
use App\Support\Money\Money;
use App\Support\Money\PayList;
use App\Support\Money\Wages;
use App\Support\Text;
use Brick\Math\BigDecimal;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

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
        $payment = MoneyOperation::paymentsFor($request->user())->with([...self::FULL, 'attachments'])->findOrFail($id);

        return view('payments.show', [
            'payment' => $payment, 'mine' => $request->user()->visibleProjects()->pluck('projects.id')->all(),
            // Everybody who was paid by the same list. They are of one project, and so is the paper, which hangs on the first of them.
            'list' => $payment->list_key === null ? collect([$payment]) : MoneyOperation::where('list_key', $payment->list_key)->with(['performer', 'attachments', 'reversal'])->orderBy('id')->get(),
        ]);
    }

    /** First whom to pay, then how much and for which invoices. A master is paid for one project at a time. */
    public function create(Request $request)
    {
        $projects = $request->user()->visibleProjects()->orderBy('code')->get()->keyBy('id');
        if ($performer = (int) $this->word($request, 'usta')) {
            return $this->performer($request, Performer::with('crew')->findOrFail($performer), $projects);
        }
        $invoice = Invoice::visibleTo($request->user())->where('status', 'posted')->find((int) $this->word($request, 'invoys'));
        $supplier = Supplier::find($invoice?->supplier_id ?? (int) $this->word($request, 'techizatci'));
        if ($supplier === null) {
            return $this->choose($request, $projects);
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

    /**
     * Suppliers and masters together, those who are owed something first. A master stands there once for every project. Without words only those who work somewhere today or are owed something.
     *
     * @param  Collection<int, Project>  $projects
     */
    private function choose(Request $request, Collection $projects)
    {
        [$query, $wages] = [$this->word($request, 'q'), collect((new Wages($projects->keys()->all()))->debts)];
        $payable = $wages->filter(fn (object $sums) => PayList::isPayable($sums, $projects[$sums->project]));
        $lists = $projects->only($payable->pluck('project')->all());
        if ($this->word($request, 'siyahi') !== '') {
            return view('invoices.projects', ['projects' => $lists, 'title' => 'Siyahı hansı layihə üçündür?', 'back' => route('payments.create'), 'backText' => 'Kimə ödənilib?', 'to' => fn (Project $project) => route('payments.list', $project->id)]);
        }
        $found = $query === '' ? $payable : $wages->filter(fn (object $sums, string $key) => $payable->has($key) || $sums->deals !== [] && ! $projects[$sums->project]->isClosed());
        $performers = Performer::matching($query)->whereIntegerInRaw('id', $found->pluck('performer')->unique())->get()->keyBy('id');
        $debts = collect(Debts::totals($projects->keys()->all()))->groupBy('supplierId')->map(fn (Collection $debts) => Debts::sum($debts->map->debt()));
        $suppliers = Supplier::orderBy('name')->orderBy('id')->get()->toBase();
        foreach (array_filter(explode(' ', Text::fold($query))) as $word) {
            $suppliers = $suppliers->filter(fn (Supplier $supplier) => str_contains(Text::fold("{$supplier->name} {$supplier->voen}"), $word));
        }
        $names = Performers::apart($performers);
        $rows = $found->filter(fn (object $sums) => $performers->has($sums->performer))->map(function (object $sums) use ($performers, $names, $projects): object {
            $who = $performers[$sums->performer];

            return (object) ['name' => $names[$who->id], 'about' => collect([Performer::KINDS[$who->kind], $who->speciality, $projects[$sums->project]->title()])->filter()->implode(', '), 'debt' => $sums->debt, 'url' => route('payments.create', ['usta' => $who->id, 'layihe' => $sums->project])];
        })->concat($suppliers->map(fn (Supplier $supplier) => (object) ['name' => $supplier->name, 'about' => collect(['Təchizatçı', $supplier->categories])->filter()->implode(', '), 'debt' => $debts->get($supplier->id, BigDecimal::zero()), 'url' => route('payments.create', ['techizatci' => $supplier->id])]));

        return view('payments.choose', ['rows' => $this->paged($rows->sortBy(fn (object $row) => [! $row->debt->isPositive(), Text::fold($row->name), $row->about])), 'query' => $query, 'lists' => $lists]);
    }

    /**
     * One master, or the owner of a machine, in one project. If he is in several of them, that is asked first.
     *
     * @param  Collection<int, Project>  $projects
     */
    private function performer(Request $request, Performer $performer, Collection $projects)
    {
        $asked = (int) $this->word($request, 'layihe');
        abort_if($asked && ! $projects->has($asked), 404);
        $his = Deal::where('performer_id', $performer->id)->whereIntegerInRaw('project_id', $asked ? [$asked] : $projects->keys())->distinct()->pluck('project_id');
        if (! $asked || $his->isEmpty()) {
            return redirect()->route('payments.create', $his->count() === 1 ? ['usta' => $performer->id, 'layihe' => $his[0]] : ['q' => $performer->name]);
        }
        [$project, $sums, $typed] = [$projects[$asked], (new Wages([$asked]))->debt($performer->id, $asked), Amount::money($request->old('amount'))];

        return view('payments.performer', [
            'performer' => $performer, 'project' => $project, 'sums' => $sums, 'accounts' => Cash::choices(), 'rents' => array_filter($sums->deals, fn (object $deal) => $deal->machine_id !== null) !== [],
            // Of what was typed. In a closed project there is no advance to say yes to.
            'more' => $typed?->isGreaterThan($sums->debt) && ! $project->isClosed() ? $typed->minus($sums->debt) : null,
        ]);
    }

    public function store(Request $request)
    {
        if ($request->has('performer_id')) {
            return $this->payPerformer($request);
        }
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

    private function payPerformer(Request $request)
    {
        $project = $this->project($request, $request->integer('project_id'));
        $data = $request->validate([
            'performer_id' => 'required|integer',
            'amount' => ['required', new Amount(scale: 2)],
            'happened_on' => 'required|'.self::DAY.'|before_or_equal:today',
            'account_id' => 'required|integer|exists:accounts,id',
            'document' => 'nullable|string|max:100',
            'advance' => 'nullable|string',
            'photo' => Attachment::RULES,
            'form_key' => 'required|uuid',
        ], Attachment::TEXTS);
        $payment = $this->money->payPerformer(Performer::findOrFail($data['performer_id']), $project, $request->user(), [
            'from_account_id' => (int) $data['account_id'], 'amount' => (string) Amount::parse($data['amount']), 'happened_on' => $data['happened_on'], 'document' => $data['document'] ?? null, 'form_key' => $data['form_key'],
        ], $data['advance'] ?? '', $request->file('photo'));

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
