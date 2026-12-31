<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\TakesFiles;
use App\Models\Attachment;
use App\Models\Deal;
use App\Models\EstimateLine;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Performer;
use App\Models\Project;
use App\Rules\Amount;
use App\Support\Labour\Machines;
use App\Support\Money\Cash;
use App\Support\Money\Debts;
use App\Support\Money\Money;
use App\Support\Supply\Items;
use App\Support\Text;
use App\Support\Words;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ExpenseController extends Controller
{
    use TakesFiles;

    /** Address => name in the filter */
    public const FILTERS = ['' => 'Bütün xərclər', 'borc' => 'Ödənilməyib'];

    private const SHOWN = 50;

    /** The answer that the money is for nobody of those who have terms in the project. */
    private const NOBODY = 'none';

    public function __construct(private Money $money) {}

    public function index(Request $request)
    {
        [$query, $state] = [$this->word($request, 'q'), $this->word($request, 'hal')];
        $projects = $request->user()->visibleProjects()->get(['projects.id', 'code', 'name'])->keyBy('id');
        $list = Expense::visibleTo($request->user())->orderByDesc('spent_on')->orderByDesc('id');
        $words = array_filter(explode(' ', Text::fold($query)));
        $categories = $words || $request->user()->can('direct') ? ExpenseCategory::orderBy('id')->pluck('name', 'id')->all() : [];
        foreach ($words as $word) {
            $list->where(fn (Builder $query) => $query->whereRaw(...Words::in('payee', $word))->orWhereRaw(...Words::in(Words::day('spent_on'), $word))
                ->orWhereIntegerInRaw('category_id', Words::named($categories, $word))->orWhereIntegerInRaw('project_id', Words::named($projects->map->title()->all(), $word)));
        }
        if ($state === 'borc') {
            $paid = Debts::paidExpenses($projects->modelKeys());
            $list->whereIntegerInRaw('id', $list->clone()->whereNull('cancelled_at')->toBase()->get(['id', 'amount'])->filter(fn (object $row) => decimal($row->amount)->isGreaterThan($paid[$row->id] ?? 0))->pluck('id'));
        }
        $page = $list->with(['project', 'category'])->simplePaginate(self::PAGE, pageName: 'sehife')->withQueryString();
        $paid = Debts::paidExpenses($projects->modelKeys(), $page->getCollection()->modelKeys());

        return view('expenses.index', [
            'expenses' => $page->through(fn (Expense $expense) => $this->state($expense, $paid[$expense->id] ?? BigDecimal::zero())), 'query' => $query, 'chosen' => $state, 'categories' => $categories,
            'covers' => $request->user()->can('direct') ? self::covers() : [],
        ]);
    }

    /** @return array<int, ?string> what each category is about, as the form of the director shows it */
    private static function covers(): array
    {
        return ExpenseCategory::orderBy('id')->pluck('covers', 'id')->all();
    }

    /** @return array{expense: Expense, paid: BigDecimal, left: BigDecimal, state: string} */
    private function state(Expense $expense, BigDecimal $paid): array
    {
        $left = $expense->cancelled_at ? BigDecimal::zero() : BigDecimal::of($expense->amount)->minus($paid);

        return ['expense' => $expense, 'paid' => $paid, 'left' => $left, 'state' => match (true) {
            $expense->cancelled_at !== null => 'cancelled',
            $left->isZero() => 'paid',
            $paid->isZero() => 'unpaid',
            default => 'part',
        }];
    }

    /** First the project, then the expense. A line of the estimate can be chosen on the way. */
    public function create(Request $request)
    {
        $id = (int) $this->word($request, 'layihe');
        if (! $id) {
            $open = $request->user()->visibleProjects()->where('status', '!=', 'closed')->orderBy('code')->get();
            $to = fn (Project $project) => route('expenses.create', ['layihe' => $project->id]);

            return $open->count() === 1 ? redirect($to($open->first())) : view('invoices.projects', ['projects' => $open, 'title' => 'Xərc hansı layihə üçündür?', 'back' => route('expenses'), 'backText' => 'Əlavə xərclər', 'to' => $to]);
        }
        $project = $this->openProject($request, $id);
        [$line, $performers] = [$this->word($request, 'setir'), self::performers($project)];

        return view('expenses.form', [
            'project' => $project, 'line' => $line === '' ? null : $this->line($project, $line), 'performers' => $performers, 'isAsked' => $performers && self::isOfPerformers((int) old('category_id')),
            'categories' => ExpenseCategory::orderBy('id')->pluck('name', 'id'), 'accounts' => Cash::choices(), 'holding' => $this->holding($request, $project),
        ]);
    }

    /** What the answer "this is another expense" would say yes to, when the form has come back to ask about a machine. */
    private function holding(Request $request, Project $project): ?string
    {
        return $request->session()->get('errors')?->has('included') ? Machines::included($project, ExpenseCategory::find((int) $request->old('category_id'))?->covers, (string) $request->old('spent_on'))?->mark : null;
    }

    /** @return array<int, string> those who have terms in the project. Whoever is still to be paid for work that is over is among them */
    private static function performers(Project $project): array
    {
        return Performer::whereIn('id', Deal::select('performer_id')->where('project_id', $project->id)->whereNotNull('performer_id'))->orderBy('name')->orderBy('id')->get()
            ->mapWithKeys(fn (Performer $performer) => [$performer->id => $performer->said()])->all();
    }

    private static function isOfPerformers(int $category): bool
    {
        return ExpenseCategory::whereKey($category)->whereIn('covers', ExpenseCategory::OF_PERFORMERS)->exists();
    }

    private function line(Project $project, string $ref): EstimateLine
    {
        abort_unless(preg_match('/^[0-9]{1,15}$/', $ref) === 1, 404);

        // While the form was open, a new version of the estimate may have left this line out. The expense is still about it.
        return Items::works($project, $project->sites->modelKeys(), also: [(int) $ref])->findOrFail((int) $ref);
    }

    public function pickLine(Request $request, int $id)
    {
        $project = $this->openProject($request, $id);
        $text = $this->word($request, 'q');
        $found = Items::matching(Items::works($project, $project->sites->modelKeys())->get()->toBase(), $text);

        return view('items.lines', [
            'title' => 'Smetanın sətri', 'intro' => 'Xərc smetanın hansı sətrinə aiddir?', 'empty' => 'Bu layihənin smetasında hələ sətir yoxdur.',
            'back' => route('expenses.create', ['layihe' => $id]), 'backText' => 'Yeni xərc', 'items' => $found->take(self::SHOWN), 'total' => $found->count(), 'query' => $text,
            'to' => fn (EstimateLine $line) => route('expenses.create', ['layihe' => $id, 'setir' => $line->id]),
            'beside' => $found->take(self::SHOWN)->mapWithKeys(fn (EstimateLine $line) => [$line->ref() => qty($line->quantity).' '.$line->unit]),
        ]);
    }

    public function store(Request $request)
    {
        $project = $this->openProject($request, $request->integer('project_id'));
        $performers = self::performers($project);
        $data = $request->validate([
            'estimate_line_id' => ['nullable', 'integer', Rule::exists('estimate_lines', 'id')->whereIn('estimate_id', $project->estimates()->reorder()->pluck('id')->all())],
            'category_id' => 'required|integer|exists:expense_categories,id',
            'whom' => $performers && self::isOfPerformers($request->integer('category_id')) ? ['required', Rule::in([...array_keys($performers), self::NOBODY])] : 'exclude',
            'payee' => 'required|string|max:200',
            'amount' => ['required', new Amount(scale: 2)],
            'spent_on' => 'required|'.self::DAY.'|before_or_equal:today',
            'account_id' => 'nullable|integer|exists:accounts,id',
            'included' => 'nullable|string|max:100',
            'photo' => Attachment::RULES,
            'form_key' => 'required|uuid',
        ], [...Attachment::TEXTS, 'whom.required' => 'Bu layihədə ustalarla və ya texnika sahibləri ilə razılaşma var. Pul onlardan birinindirsə, onu seçin: onun ödənişi açılacaq. Siyahıda yoxdursa, sonuncu sətri seçin.']);
        $account = isset($data['account_id']) ? (int) $data['account_id'] : null;
        if (($data['whom'] ?? self::NOBODY) !== self::NOBODY) {
            return $this->toPayment($project, (int) $data['whom'], $data, $request->hasFile('photo'));
        }
        $expense = $this->money->addExpense($project, $request->user(), [...array_diff_key($data, ['account_id' => 0, 'photo' => 0, 'whom' => 0]), 'amount' => (string) Amount::parse($data['amount'])], $account, $request->file('photo'));
        if (! $expense->wasRecentlyCreated) {
            return redirect()->route('expenses.show', $expense->id)->with('warning', 'Bu xərc artıq yazılıb, təkrar yazılmadı. Səhvdirsə, onu ləğv edin və yenisini yazın.');
        }
        $payment = $account ? $expense->allocations()->with('operation.fromAccount')->first()->operation : null;

        return redirect()->route('expenses.show', $expense->id)->with(array_filter(['success' => 'Xərc yazıldı.', 'warning' => $payment ? $this->money->warning($payment) : null]));
    }

    /**
     * Money for somebody who has terms is no expense: what he has earned is in the cost already. His payment opens with what was typed here.
     * It keeps the key of this form, so whoever goes back and presses again does not pay him twice.
     */
    private function toPayment(Project $project, int $performer, array $data, bool $hadFile): RedirectResponse
    {
        Money::mustBeNoExpense($data['form_key']);
        $works = Deal::ofPeople()->where('project_id', $project->id)->where('performer_id', $performer)->exists();
        $who = Performer::findOrFail($performer)->name.' bu layihədə '.($works ? 'razılaşma ilə işləyir' : 'texnikasını icarəyə verir');
        $text = isset($data['account_id'])
            ? "{$who}, ona görə bu pul xərc kimi yazılmır. Məbləği, tarixi və hesabı yoxlayın, sonra “Ödənişi yaz” düyməsini basın."
            : "{$who}: ona borc razılaşması üzrə hesablanır, xərc yazmaq lazım deyil. Pul verilibsə, hesabı seçin və “Ödənişi yaz” düyməsini basın.";

        return redirect()->route('payments.create', ['usta' => $performer, 'layihe' => $project->id])->with('warning', $text.($hadFile ? ' Sənədin fotosunu yenidən seçin.' : ''))
            ->withInput(['amount' => $data['amount'], 'happened_on' => $data['spent_on'], 'account_id' => $data['account_id'] ?? '', 'form_key' => $data['form_key']]);
    }

    private function find(Request $request, int $id): Expense
    {
        return Expense::visibleTo($request->user())->with(['project', 'category'])->findOrFail($id);
    }

    public function show(Request $request, int $id)
    {
        $expense = $this->find($request, $id)->load(['user', 'attachments', 'estimateLine.site', 'estimateLine.estimate', 'allocations.operation.fromAccount', 'allocations.operation.reversal']);

        return view('expenses.show', $this->state($expense, Debts::paidExpenses(expenseId: $id)[$id] ?? BigDecimal::zero()));
    }

    /** The paper often comes later, with the payment. In a closed project too, because its debts are still paid. */
    public function attach(Request $request, int $id)
    {
        $expense = $this->find($request, $id);
        $added = $this->money->attach($expense, $this->paper($request), $request->user());

        return redirect()->route('expenses.show', $id)->with(...$added ? ['success', 'Fayl əlavə edildi.'] : ['warning', 'Bu fayl artıq əlavə edilib.']);
    }

    /** An expense that can still be paid, or the way back to its page. */
    private function owed(Request $request, int $id): array
    {
        $row = $this->state($expense = $this->find($request, $id), Debts::paidExpenses(expenseId: $id)[$id] ?? BigDecimal::zero());
        if (! $row['left']->isPositive()) {
            throw new HttpResponseException(redirect()->route('expenses.show', $id)->with('warning', $expense->cancelled_at ? 'Bu xərc ləğv edilib. Onu ödəmək olmaz.' : 'Bu xərc artıq tam ödənilib.'));
        }

        return $row;
    }

    public function payForm(Request $request, int $id)
    {
        return view('expenses.pay', [...$this->owed($request, $id), 'accounts' => Cash::choices()]);
    }

    public function pay(Request $request, int $id)
    {
        $expense = $this->find($request, $id);
        $data = $request->validate([
            'account_id' => 'required|integer|exists:accounts,id',
            'amount' => ['required', new Amount(scale: 2)],
            'happened_on' => 'required|'.self::DAY.'|before_or_equal:today',
            'document' => 'nullable|string|max:100',
            'form_key' => 'required|uuid',
        ]);
        $payment = $this->money->payExpense($expense, $request->user(), [
            'from_account_id' => (int) $data['account_id'], 'amount' => (string) Amount::parse($data['amount']), 'happened_on' => $data['happened_on'], 'document' => $data['document'] ?? null, 'form_key' => $data['form_key'],
        ]);

        return redirect()->route('expenses.show', $id)->with(PaymentController::told($payment, $this->money));
    }

    public function cancel(Request $request, int $id)
    {
        $expense = $this->find($request, $id);
        $reason = $this->reason($request, 'cancel');
        $this->money->cancelExpense($expense, $reason);

        return redirect()->route('expenses.show', $id)->with('success', 'Xərc ləğv edildi.');
    }

    public function storeCategory(Request $request)
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:100', 'unique:expense_categories,name'], 'covers' => ['nullable', Rule::in(array_keys(ExpenseCategory::COVERS))]], ['name.unique' => ExpenseCategory::TAKEN]);
        $this->money->openCategory($data['name'], $data['covers'] ?? null);

        return $this->toPart(route('expenses'), 'kateqoriya')->with('success', "«{$data['name']}» kateqoriyası əlavə edildi.");
    }

    /** What the money of each category is for. The names are given by the director, so nobody else can know it. */
    public function coverCategories(Request $request)
    {
        $data = $request->validate(['rows' => 'required|array', 'rows.*' => ['nullable', Rule::in(array_keys(ExpenseCategory::COVERS))]]);
        $this->money->cover(array_filter($data['rows'], is_int(...), ARRAY_FILTER_USE_KEY), function () use ($request) {
            if ($request->input('version') !== seen(self::covers())) {
                throw ValidationException::withMessages(['project' => 'Siz yazarkən başqa əməkdaş kateqoriyaları dəyişib. Sizin seçdikləriniz aşağıda qalıb: yoxlayın və yenidən saxlayın.']);
            }
        });

        return $this->toPart(route('expenses'), 'kateqoriya')->with('success', 'Yadda saxlanıldı.');
    }

    public function renameCategory(Request $request)
    {
        $data = $request->validate([
            'category_id' => 'required|integer|exists:expense_categories,id',
            'new_name' => ['required', 'string', 'max:100', Rule::unique('expense_categories', 'name')->ignore($request->integer('category_id'))],
        ], ['new_name.unique' => ExpenseCategory::TAKEN]);
        $this->money->rename(ExpenseCategory::findOrFail($data['category_id']), $data['new_name'], 'new_name');

        return $this->toPart(route('expenses'), 'kateqoriya')->with('success', "«{$data['new_name']}» adı yadda saxlanıldı.");
    }
}
