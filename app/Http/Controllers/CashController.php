<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\Attachment;
use App\Models\MoneyOperation;
use App\Models\Project;
use App\Models\Supplier;
use App\Rules\Amount;
use App\Support\Money\Cash;
use App\Support\Money\Debts;
use App\Support\Money\Money;
use App\Support\Money\Settled;
use App\Support\Money\SupplierDebt;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class CashController extends Controller
{
    /** Address => kind of the operation */
    public const FORMS = ['daxilolma' => 'customer_income', 'sifarisciye' => 'customer_refund', 'qaytarma' => 'supplier_refund', 'kocurme' => 'transfer', 'duzelis' => 'correction'];

    public function __construct(private Money $money) {}

    /** Every operation is here, or the balance would not add up. What it was for is told only about one's own projects. */
    public function index(Request $request)
    {
        $accounts = Account::orderBy('id')->get();
        $chosen = $accounts->find((int) $this->word($request, 'hesab'));
        $about = ['project', 'supplier', 'performer', 'allocations.expense.category', 'allocations.project'];

        return view('cash.index', [
            'accounts' => $accounts, 'balances' => Cash::balances(), 'chosen' => $chosen, 'mine' => $this->mine($request),
            'operations' => MoneyOperation::with([...$about, 'fromAccount', 'toAccount', 'user', 'attachments', 'reversal', ...array_map(fn (string $name) => "reverses.{$name}", $about)])
                ->when($chosen, fn ($query) => $query->whereRaw('? in (from_account_id, to_account_id)', [$chosen->id]))
                ->orderByDesc('happened_on')->orderByDesc('id')->simplePaginate(self::PAGE, pageName: 'sehife')->withQueryString()->fragment('emeliyyatlar'),
        ]);
    }

    /** @return array<int> */
    private function mine(Request $request): array
    {
        return $request->user()->visibleProjects()->pluck('projects.id')->all();
    }

    public function createAccount()
    {
        return view('cash.account');
    }

    public function storeAccount(Request $request)
    {
        // The second press finds the account it has just opened, so its name is not taken by someone else.
        $known = Str::isUuid($key = $request->input('form_key')) ? Account::firstWhere('form_key', $key) : null;
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('accounts')->ignore($known)],
            'kind' => ['required', Rule::in(array_keys(Account::KINDS))],
            'opening_balance' => ['required', new Amount(allowZero: true, scale: 2)],
            'opened_on' => 'required|'.self::DAY.'|before_or_equal:today',
            'form_key' => 'required|uuid',
        ], ['name.unique' => Account::TAKEN]);
        $account = $this->money->openAccount($request->user(), [...$data, 'opening_balance' => (string) Amount::parse($data['opening_balance'])]);

        return redirect()->route('cash')->with(...$account->wasRecentlyCreated ? ['success', "«{$account->name}» hesabı açıldı."] : ['warning', "«{$account->name}» hesabı artıq açılıb, təkrar yazılmadı."]);
    }

    public function renameAccount(Request $request, int $id)
    {
        $account = Account::findOrFail($id);
        $name = $request->validate(['name' => ['required', 'string', 'max:100', Rule::unique('accounts')->ignore($account)]], ['name.unique' => Account::TAKEN])['name'];
        $this->money->rename($account, $name);

        return $this->toPart(route('cash', ['hesab' => $id]), 'emeliyyatlar')->with('success', "«{$name}» adı yadda saxlanıldı.");
    }

    public function create(Request $request, string $form)
    {
        $accounts = Cash::choices();
        if (count($accounts) < ($form === 'kocurme' ? 2 : 1)) {
            return redirect()->route('cash.account')->with('warning', $accounts ? 'Köçürmə üçün iki hesab lazımdır. İkinci hesabı açın.' : 'Əvvəlcə kassa və ya bank hesabı açın.');
        }
        $projects = $request->user()->visibleProjects()->with('customer')->orderBy('code')->get()->keyBy('id');
        $came = null;
        if ($form === 'sifarisciye') {
            // Only what has come can go back, and how much that is stands beside the name of the project.
            $settled = new Settled($projects->modelKeys());
            $projects = $projects->filter(fn (Project $project) => $settled->of($project->id)->came->isPositive());
            if ($projects->isEmpty()) {
                return redirect()->route('cash')->with('warning', 'Sifarişçilərdən hələ pul gəlməyib, ona görə qaytarılası məbləğ yoxdur.');
            }
            $came = fn (Project $project): string => ', gəlib: '.azn($settled->of($project->id)->came).' AZN';
        }
        $advances = $form === 'qaytarma' ? $this->advances($projects) : [];
        if ($form === 'qaytarma' && ! $advances) {
            return redirect()->route('cash')->with('warning', 'Təchizatçılarda avans yoxdur. Material geri verilibsə, əvvəlcə anbarda onun qaytarılması yazılmalıdır.');
        }

        return view('cash.form', [
            'form' => $form, 'kind' => self::FORMS[$form], 'accounts' => $accounts, 'advances' => $advances,
            'projects' => $projects->map(fn (Project $project) => "{$project->title()} ({$project->customer->name})".($came ? $came($project) : ''))->all(),
        ]);
    }

    /**
     * @param  Collection<int, Project>  $projects
     * @return array<string, string> suppliers who have been given more than they have brought, by "supplier-project"
     */
    private function advances(Collection $projects): array
    {
        $found = collect(Debts::totals($projects->modelKeys()))->filter(fn (SupplierDebt $debt) => $debt->advance->isPositive());
        $names = Supplier::findMany($found->pluck('supplierId')->unique())->pluck('name', 'id');

        return $found->mapWithKeys(fn (SupplierDebt $debt) => ["{$debt->supplierId}-{$debt->projectId}" => "{$names[$debt->supplierId]}, {$projects[$debt->projectId]->title()}, avans: ".azn($debt->advance).' AZN'])->sort()->all();
    }

    public function store(Request $request, string $form)
    {
        $kind = self::FORMS[$form];
        $account = 'required|integer|exists:accounts,id';
        $data = $request->validate([
            ...match ($kind) {
                'customer_income' => [
                    'project_id' => ['required', 'integer', Rule::in($this->mine($request))], 'purpose' => ['required', Rule::in(array_keys(MoneyOperation::INCOMES))],
                    'to_account_id' => $account, 'document' => 'nullable|string|max:100', 'photo' => Attachment::RULES,
                ],
                'customer_refund' => ['project_id' => ['required', 'integer', Rule::in($this->mine($request))], 'from_account_id' => $account, 'reason' => 'required|string|max:300', 'document' => 'nullable|string|max:100'],
                // The advance itself is checked behind the lock: after the first press there may be none any more, and the second press is no mistake.
                'supplier_refund' => ['advance' => ['required', 'regex:/^\d{1,15}-\d{1,15}$/'], 'to_account_id' => $account, 'document' => 'nullable|string|max:100'],
                'transfer' => ['from_account_id' => $account, 'to_account_id' => $account, 'document' => 'nullable|string|max:100'],
                'correction' => ['account_id' => $account, 'direction' => 'required|in:up,down', 'reason' => 'required|string|max:300'],
            },
            'amount' => ['required', new Amount(scale: 2)],
            'happened_on' => 'required|'.self::DAY.'|before_or_equal:today',
            'form_key' => 'required|uuid',
        ], ['reason.required' => 'Səbəbi yazın.', 'advance.regex' => 'Siyahıdan seçin.', 'purpose.*' => 'Siyahıdan seçin.', ...Attachment::TEXTS]);
        if ($kind === 'correction') {
            $data[$data['direction'] === 'up' ? 'to_account_id' : 'from_account_id'] = $data['account_id'];
        }
        $values = [
            ...array_map(intval(...), array_intersect_key($data, array_flip(['project_id', 'from_account_id', 'to_account_id']))),
            ...array_intersect_key($data, array_flip(['happened_on', 'document', 'purpose', 'reason', 'form_key'])),
            'kind' => $kind, 'amount' => (string) Amount::parse($data['amount']),
        ];
        if ($kind === 'supplier_refund') {
            [$supplier, $project] = explode('-', $data['advance']);
            $operation = $this->money->takeBack(Supplier::findOrFail($supplier), $request->user()->visibleProjects()->findOrFail($project), $request->user(), $values);
        } elseif ($kind === 'customer_refund') {
            $operation = $this->money->giveBack($request->user()->visibleProjects()->findOrFail($values['project_id']), $request->user(), $values);
        } else {
            $operation = $this->money->operate($request->user(), $values, $kind === 'customer_income' ? $request->file('photo') : null);
        }

        return redirect()->route('cash')->with(PaymentController::told($operation, $this->money));
    }

    /** A payment is turned back here as well: it is an operation like the others. */
    public function reverse(Request $request, int $id)
    {
        $operation = MoneyOperation::with('allocations')->findOrFail($id);
        abort_unless($operation->isWithin($this->mine($request)), 404);
        $reason = $this->reason($request, "geri{$id}");
        $back = $this->inBag("geri{$id}", fn () => $this->money->reverse($operation, $reason, $request->user()));

        return ($operation->isPayment() ? redirect()->route('payments.show', $id) : $this->toPart(route('cash'), 'emeliyyatlar'))->with(array_filter(['success' => 'Əməliyyat geri alındı.', 'warning' => $this->money->warning($back)]));
    }

    public function report(Request $request)
    {
        $check = $this->checkPeriod($period = $this->period($request));

        return view('cash.report', ['period' => $period, 'rows' => $check->fails() ? null : Cash::report($period['bas'], $period['son'])])->withErrors($check);
    }

    public function excel(Request $request)
    {
        $period = $this->period($request);
        if ($this->checkPeriod($period)->fails()) {
            return redirect()->route('cash.report', $period);
        }
        $book = Cash::sheet($period['bas'], $period['son']);

        return response()->streamDownload(fn () => (new Xlsx($book))->save('php://output'), "Kassa_hesabati_{$period['bas']}_{$period['son']}.xlsx", ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Cache-Control' => 'private, no-store']);
    }
}
