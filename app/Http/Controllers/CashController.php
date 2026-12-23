<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\MoneyOperation;
use App\Rules\Amount;
use App\Support\Cash;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class CashController extends Controller
{
    /** Address => kind of the operation */
    public const FORMS = ['daxilolma' => 'customer_income', 'kocurme' => 'transfer', 'duzelis' => 'correction'];

    public function __construct(private Money $money) {}

    /** Every operation is here, or the balance would not add up. What it was for is told only about one's own projects. */
    public function index(Request $request)
    {
        $accounts = Account::orderBy('id')->get();
        $chosen = $accounts->find((int) $this->word($request, 'hesab'));
        $about = ['project', 'supplier', 'allocations.expense.category', 'allocations.project'];

        return view('cash.index', [
            'accounts' => $accounts, 'balances' => Cash::balances(), 'chosen' => $chosen, 'mine' => $this->mine($request),
            'operations' => MoneyOperation::with([...$about, 'fromAccount', 'toAccount', 'user', 'reversal', ...array_map(fn (string $name) => "reverses.{$name}", $about)])
                ->when($chosen, fn ($query) => $query->where(fn ($query) => $query->where('from_account_id', $chosen->id)->orWhere('to_account_id', $chosen->id)))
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
        ], ['name.unique' => 'Belə adlı hesab artıq var.']);
        $account = $this->money->openAccount($request->user(), [...$data, 'opening_balance' => (string) Amount::parse($data['opening_balance'])]);

        return redirect()->route('cash')->with(...$account->wasRecentlyCreated ? ['success', "«{$account->name}» hesabı açıldı."] : ['warning', "«{$account->name}» hesabı artıq açılıb, təkrar yazılmadı."]);
    }

    public function create(Request $request, string $form)
    {
        $accounts = Cash::choices();
        if (count($accounts) < ($form === 'kocurme' ? 2 : 1)) {
            return redirect()->route('cash.account')->with('warning', $accounts ? 'Köçürmə üçün iki hesab lazımdır. İkinci hesabı açın.' : 'Əvvəlcə kassa və ya bank hesabı açın.');
        }

        return view('cash.form', [
            'form' => $form, 'kind' => self::FORMS[$form], 'accounts' => $accounts,
            'projects' => $request->user()->visibleProjects()->with('customer')->orderBy('code')->get()->mapWithKeys(fn ($project) => [$project->id => "{$project->title()} ({$project->customer->name})"])->all(),
        ]);
    }

    public function store(Request $request, string $form)
    {
        $kind = self::FORMS[$form];
        $account = 'required|integer|exists:accounts,id';
        $data = $request->validate([
            ...match ($kind) {
                'customer_income' => ['project_id' => ['required', 'integer', Rule::in($this->mine($request))], 'to_account_id' => $account, 'document' => 'nullable|string|max:100'],
                'transfer' => ['from_account_id' => $account, 'to_account_id' => $account, 'document' => 'nullable|string|max:100'],
                'correction' => ['account_id' => $account, 'direction' => 'required|in:up,down', 'reason' => 'required|string|max:300'],
            },
            'amount' => ['required', new Amount(scale: 2)],
            'happened_on' => 'required|'.self::DAY.'|before_or_equal:today',
            'form_key' => 'required|uuid',
        ], ['reason.required' => 'Səbəbi yazın.']);
        if ($kind === 'correction') {
            $data[$data['direction'] === 'up' ? 'to_account_id' : 'from_account_id'] = $data['account_id'];
        }
        $operation = $this->money->operate($request->user(), [
            ...array_map(intval(...), array_intersect_key($data, array_flip(['project_id', 'from_account_id', 'to_account_id']))),
            ...array_intersect_key($data, array_flip(['happened_on', 'document', 'reason', 'form_key'])),
            'kind' => $kind, 'amount' => (string) Amount::parse($data['amount']),
        ]);

        return redirect()->route('cash')->with(PaymentController::told($operation, $this->money));
    }

    /** A payment is turned back here as well: it is an operation like the others. */
    public function reverse(Request $request, int $id)
    {
        $operation = MoneyOperation::with('allocations')->findOrFail($id);
        abort_unless($operation->isWithin($this->mine($request)), 404);
        $reason = $this->reason($request, "geri{$id}");
        $back = $this->inBag("geri{$id}", fn () => $this->money->reverse($operation, $reason, $request->user()));

        return redirect()->to($operation->isPayment() ? route('payments.show', $id) : route('cash').'#emeliyyatlar')->with(array_filter(['success' => 'Əməliyyat geri alındı.', 'warning' => $this->money->warning($back)]));
    }

    /** This month, until another period is chosen. */
    private function period(Request $request): array
    {
        return ['bas' => $this->word($request, 'bas') ?: today()->startOfMonth()->format('Y-m-d'), 'son' => $this->word($request, 'son') ?: today()->format('Y-m-d')];
    }

    private function check(array $period)
    {
        return validator($period, ['bas' => self::DAY, 'son' => self::DAY.'|after_or_equal:bas'], ['son.after_or_equal' => 'Dövrün sonu əvvəlindən tez ola bilməz.']);
    }

    public function report(Request $request)
    {
        $check = $this->check($period = $this->period($request));

        return view('cash.report', ['period' => $period, 'rows' => $check->fails() ? null : Cash::report($period['bas'], $period['son'])])->withErrors($check);
    }

    public function excel(Request $request)
    {
        $period = $this->period($request);
        if ($this->check($period)->fails()) {
            return redirect()->route('cash.report', $period);
        }
        $book = Cash::sheet($period['bas'], $period['son']);

        return response()->streamDownload(fn () => (new Xlsx($book))->save('php://output'), "Kassa_hesabati_{$period['bas']}_{$period['son']}.xlsx", ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Cache-Control' => 'private, no-store']);
    }
}
