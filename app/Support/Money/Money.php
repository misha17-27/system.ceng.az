<?php

namespace App\Support\Money;

use App\Models\Account;
use App\Models\Attachment;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\MoneyOperation;
use App\Models\PaymentAllocation;
use App\Models\Performer;
use App\Models\Project;
use App\Models\Supplier;
use App\Models\User;
use App\Support\Labour\Machines;
use App\Support\Notices;
use App\Support\Text;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Accounts, payments, income, transfers and expenses. A written operation is only ever turned back by the opposite one. */
class Money
{
    /**
     * Everybody who writes about money waits for each other, so the same cash cannot be paid out twice.
     * The first step is a write that changes nothing, see Project::exclusively(). The row of the first
     * category is the lock, because it is always there.
     */
    public static function exclusively(callable $work): mixed
    {
        return all_or_nothing(function () use ($work) {
            DB::table('expense_categories')->whereRaw('id = (select min(id) from expense_categories)')->update(['name' => DB::raw('name')]);

            return $work();
        });
    }

    /** @param array{name: string, kind: string, opening_balance: string, opened_on: string, form_key: string} $data */
    public function openAccount(User $user, array $data): Account
    {
        return self::exclusively(function () use ($user, $data) {
            if ($known = Account::firstWhere('form_key', $data['form_key'])) {
                return $known;
            }
            $this->mustBeFree($account = new Account([...$data, 'user_id' => $user->id]), $account->name);
            $account->save();
            journal("Hesab açıldı: {$account->name}");

            return $account;
        });
    }

    /** @param ?string $covers  see ExpenseCategory::COVERS */
    public function openCategory(string $name, ?string $covers = null): void
    {
        self::exclusively(function () use ($name, $covers) {
            $this->mustBeFree(new ExpenseCategory, $name);
            ExpenseCategory::create(['name' => $name, 'covers' => $covers]);
            journal("Xərc kateqoriyası əlavə edildi: {$name}");
        });
    }

    /**
     * What the expenses of each category are about.
     *
     * @param  array<int, ?string>  $covers  by category, see ExpenseCategory::COVERS. What is not there stays as it is
     * @param  callable  $guard  refuses if somebody else has changed them since the page was opened
     */
    public function cover(array $covers, callable $guard): void
    {
        self::exclusively(function () use ($covers, $guard) {
            $changed = ExpenseCategory::orderBy('id')->findMany(array_keys($covers))->filter(fn (ExpenseCategory $category) => $category->covers !== $covers[$category->id]);
            if ($changed->isEmpty()) {
                return;
            }
            $guard();
            rewrite('expense_categories', $changed->map(fn (ExpenseCategory $category) => [...$category->getAttributes(), 'covers' => $covers[$category->id], 'updated_at' => now()->format('Y-m-d H:i:s')])->values()->all());
            journal('Xərc kateqoriyaları nəyə aiddir: '.$changed->map(fn (ExpenseCategory $category) => "{$category->name} → ".Text::lower(ExpenseCategory::COVERS[$covers[$category->id]] ?? ExpenseCategory::ORDINARY))->implode(', '));
        });
    }

    /** Somebody may have taken the name since the form was checked. */
    private function mustBeFree(Account|ExpenseCategory $what, string $name, string $field = 'name'): void
    {
        if ($what->newQuery()->where('name', $name)->whereKeyNot($what->getKey())->exists()) {
            throw ValidationException::withMessages([$field => $what::TAKEN]);
        }
    }

    /** The former name stays in the journal, because older papers and entries say it. */
    public function rename(Account|ExpenseCategory $what, string $name, string $field = 'name'): void
    {
        self::exclusively(function () use ($what, $name, $field) {
            $former = $what->refresh()->name;
            if ($former !== $name) {
                $this->mustBeFree($what, $name, $field);
                $what->update(['name' => $name]);
                journal(($what instanceof Account ? 'Hesabın' : 'Xərc kateqoriyasının')." adı dəyişdirildi: {$former} → {$name}");
            }
        });
    }

    /**
     * Income from a customer, a transfer or a correction of a balance.
     *
     * @param  array{kind: string, from_account_id?: ?int, to_account_id?: ?int, project_id?: int, purpose?: string, amount: string, happened_on: string, document?: ?string, reason?: string, form_key: string}  $data
     */
    public function operate(User $user, array $data, ?UploadedFile $file = null): MoneyOperation
    {
        return self::exclusively(function () use ($user, $data, $file) {
            if ($known = MoneyOperation::firstWhere('form_key', $data['form_key'])) {
                return $known;
            }
            if (($data['from_account_id'] ?? 0) === ($data['to_account_id'] ?? null)) {
                throw ValidationException::withMessages(['to_account_id' => 'Pul eyni hesaba köçürülə bilməz. Başqa hesab seçin.']);
            }
            $operation = $this->write($user, $data);
            Attachment::keep($file, $operation, $user);
            $accounts = collect([$operation->fromAccount?->name, $operation->toAccount?->name])->filter()->implode(' → ');
            journal(MoneyOperation::KINDS[$operation->kind].": {$accounts}".($operation->reason ? ". Səbəb: {$operation->reason}" : ''), $operation->project);

            return $operation;
        });
    }

    /**
     * The accounts have to be there on that day already, and a cash box gives out no more than there is in it, on that day and on every later one.
     *
     * @param  array{from_account_id?: ?int, to_account_id?: ?int, happened_on: string, amount: string}  $data  of a list: the sum of all of it
     * @param  string  $dayField  how the form calls the day, so that a refusal is shown at it
     */
    private function mustAfford(array $data, string $dayField = 'happened_on', bool $isList = false): void
    {
        $accounts = Account::find(array_filter([$data['from_account_id'] ?? null, $data['to_account_id'] ?? null]))->keyBy('id');
        foreach ($accounts as $account) {
            if ($account->opened_on->format('Y-m-d') > $data['happened_on']) {
                throw ValidationException::withMessages([$dayField => "«{$account->name}» hesabı {$account->opened_on->format('d.m.Y')} tarixindən aparılır. Daha əvvəlki tarix yazmaq olmaz."]);
            }
        }
        $from = $accounts->get($data['from_account_id'] ?? 0);
        if ($from?->isCash()) {
            $here = BigDecimal::max(Cash::lowest($from, $data['happened_on']), 0);
            if ($here->isLessThan($data['amount'])) {
                throw ValidationException::withMessages($isList
                    ? ['account_id' => "«{$from->name}» hesabında cəmi ".azn($here).' AZN var, siyahıda isə '.azn($data['amount']).' AZN yazılıb. Heç kimə ödəniş yazılmadı.']
                    : ['amount' => "«{$from->name}» hesabında cəmi ".azn($here).' AZN var. Bundan çox çıxmaq olmaz.']);
            }
        }
    }

    /**
     * @param  list<array{invoice_id?: int, expense_id?: int, project_id: int, amount: string}>  $allocations
     * @param  string  $dayField  see mustAfford()
     */
    private function write(User $user, array $data, array $allocations = [], string $dayField = 'happened_on'): MoneyOperation
    {
        $this->mustAfford($data, $dayField);
        $operation = MoneyOperation::create([...$data, 'user_id' => $user->id]);
        foreach ($allocations as $allocation) {
            $operation->allocations()->create($allocation);
        }

        return $operation;
    }

    /** The bank may lend, so a balance below zero is only told about, on whatever day it happens. */
    public function warning(MoneyOperation $operation): ?string
    {
        $account = $operation->loadMissing('fromAccount')->fromAccount;
        if ($account === null || $account->isCash()) {
            return null;
        }
        $lowest = Cash::lowest($account, $operation->happened_on->format('Y-m-d'));

        return $lowest->isNegative() ? "«{$account->name}» hesabında qalıq mənfiyə düşür: ".azn($lowest).' AZN. Məbləği və tarixi yoxlayın.' : null;
    }

    /**
     * A payment to a supplier. Every part of it belongs to a project: to one of its invoices, or to it as an advance.
     *
     * @param  array{from_account_id: int, amount: string, happened_on: string, document: ?string, form_key: string}  $data
     * @param  array<string, string>  $rows  typed amounts by "invoice-project"; none: from the oldest invoice on
     * @param  Collection<int, Project>  $projects  the ones this person sees
     */
    public function paySupplier(Supplier $supplier, User $user, array $data, array $rows, ?int $advanceProject, Collection $projects): MoneyOperation
    {
        return self::exclusively(function () use ($supplier, $user, $data, $rows, $advanceProject, $projects) {
            if ($known = MoneyOperation::firstWhere('form_key', $data['form_key'])) {
                return $known;
            }
            $open = self::payable($supplier->id, $projects->modelKeys());
            $rest = BigDecimal::of($data['amount']);
            $this->mustFit($rows, $open, $rest);
            $allocations = [];
            foreach ($rows ?: $open as $key => $amount) {
                $part = BigDecimal::min($amount, $rest);
                if ($part->isPositive()) {
                    [$invoice, $project] = explode('-', $key);
                    $allocations[] = ['invoice_id' => (int) $invoice, 'project_id' => (int) $project, 'amount' => (string) $part];
                    $rest = $rest->minus($part);
                }
            }
            if ($rest->isPositive()) {
                if (! $projects->contains($advanceProject)) {
                    throw ValidationException::withMessages(['advance_project_id' => azn($rest).' AZN heç bir invoysa aid deyil və avans kimi qalacaq. Avansın layihəsini seçin və ya məbləği düzəldin.']);
                }
                if (Project::findOrFail($advanceProject)->isClosed()) {
                    throw ValidationException::withMessages(['advance_project_id' => 'Bu layihə bağlanıb və ona yeni invoys yazılmayacaq. Avans üçün başqa layihə seçin və ya məbləği düzəldin.']);
                }
                $allocations[] = ['project_id' => $advanceProject, 'amount' => (string) $rest];
            }
            $operation = $this->write($user, [...$data, 'kind' => 'supplier_payment', 'supplier_id' => $supplier->id], $allocations);
            Notices::payments($supplier->id);
            journal("{$operation->title()} yazıldı: {$supplier->name}", $this->onlyProject($allocations));

            return $operation;
        });
    }

    /**
     * A master, a crew or a contractor is paid for one project at a time. Whether it is an advance, a part or the last payment follows from the debt.
     * In a closed project only the debt can be paid, so the lock of the money is enough here: Project::exclusively() would refuse it.
     *
     * @param  array{from_account_id: int, amount: string, happened_on: string, document: ?string, form_key: string}  $data
     * @param  bool|string  $isConfirmed  somebody has seen how much of it is more than the debt: true for whatever it is, or the tick of the page, see PayList::mark()
     */
    public function payPerformer(Performer $performer, Project $project, User $user, array $data, bool|string $isConfirmed, ?UploadedFile $file = null): MoneyOperation
    {
        return self::exclusively(function () use ($performer, $project, $user, $data, $isConfirmed, $file) {
            if ($known = MoneyOperation::firstWhere('form_key', $data['form_key'])) {
                return $known;
            }
            self::mustBeNoExpense($data['form_key']);
            [$sums, $amount] = [(new Wages([$project->refresh()->id]))->debt($performer->id, $project->id), BigDecimal::of($data['amount'])];
            $this->mustBeMeant($performer, $project, $sums, $amount, $isConfirmed);
            $operation = $this->write($user, [...$data, 'kind' => 'performer_payment', 'project_id' => $project->id, 'performer_id' => $performer->id, 'purpose' => PayList::purpose($sums, $amount)], [['project_id' => $project->id, 'amount' => $data['amount']]]);
            Attachment::keep($file, $operation, $user);
            journal("{$operation->title()} yazıldı: {$performer->name}", $project);
            Notices::wagesPaid($project->id);

            return $operation;
        });
    }

    /** The payment of a master opens out of the form of an expense, with its key: the same money is not written as both. */
    public static function mustBeNoExpense(string $key): void
    {
        if ($expense = Expense::where('form_key', $key)->whereNull('cancelled_at')->first()) {
            throw ValidationException::withMessages(['project' => "Bu pul artıq xərc kimi yazılıb: {$expense->title()}. Səhvdirsə, əvvəlcə onu ləğv edin."]);
        }
    }

    /** More than the debt is an advance, and somebody has to say that this is meant. @param object $sums one of Wages::$debts */
    private function mustBeMeant(Performer $performer, Project $project, object $sums, BigDecimal $amount, bool|string $isConfirmed): void
    {
        if ($sums->deals === []) {
            throw ValidationException::withMessages(['project' => "Bu layihədə onunla razılaşma yoxdur: {$performer->name}. Əvvəlcə razılaşma yazılmalıdır."]);
        }
        $more = $amount->minus($sums->debt);
        if ($more->isPositive() && $project->isClosed()) {
            throw ValidationException::withMessages(['amount' => PayList::noAdvance($sums)]);
        }
        if ($more->isPositive() && $isConfirmed !== true && $isConfirmed !== PayList::mark([$performer->id => $more])) {
            throw ValidationException::withMessages(['advance' => ($sums->debt->isZero() ? 'Ona borc yoxdur: ' : 'Ona borc '.azn($sums->debt).' AZN-dir: ').azn($more).' AZN avans olacaq. Avans verirsinizsə, bunu təsdiqləyin.']);
        }
    }

    /**
     * "Siyahı ilə ödə": many masters of one project at once, everyone with an operation of his own. All of them are written or none, and the account is asked once for the whole sum.
     *
     * @param  array{from_account_id: int, happened_on: string, form_key: string}  $data
     * @param  array<int, BigDecimal>  $sums  by performer, all of them above zero
     * @param  string  $seen  what the page said of everybody, see PayList::version()
     * @param  ?string  $confirmed  the tick beside the advances, see PayList::mark()
     * @return ?Collection<int, MoneyOperation>  null if this very list has been written before
     */
    public function payList(Project $project, User $user, array $data, array $sums, string $seen, ?string $confirmed, ?UploadedFile $file = null): ?Collection
    {
        return self::exclusively(function () use ($project, $user, $data, $sums, $seen, $confirmed, $file) {
            $ofThisList = MoneyOperation::where('list_key', $data['form_key'])->orderBy('id');
            if ($ofThisList->exists()) {
                return null;
            }
            $list = new PayList($project->refresh());
            $list->mustBeAs($seen, $sums);
            $list->mustBeMeant($sums, $confirmed);
            $common = ['kind' => 'performer_payment', 'project_id' => $project->id, 'from_account_id' => $data['from_account_id'], 'happened_on' => $data['happened_on'], 'list_key' => $data['form_key'], 'user_id' => $user->id];
            $this->mustAfford([...$common, 'amount' => (string) Debts::sum($sums)], isList: true);
            // In one statement, in the order of the page. The paper of the whole list hangs on the first of them, see MoneyOperation::attachments().
            $chosen = $list->rows->intersectByKeys($sums);
            MoneyOperation::insert($chosen->map(function (object $row, int $who) use ($common, $sums): array {
                $payment = new MoneyOperation([...$common, 'performer_id' => $who, 'purpose' => PayList::purpose($row->sums, $sums[$who]), 'amount' => (string) $sums[$who]]);
                $payment->mustMove();

                return [...$payment->getAttributes(), 'created_at' => $payment->freshTimestampString()];
            })->values()->all());
            $payments = $ofThisList->get();
            PaymentAllocation::insert($payments->map(fn (MoneyOperation $payment) => ['operation_id' => $payment->id, 'project_id' => $project->id, 'amount' => $payment->amount])->all());
            Attachment::keep($file, $payments[0]->setRelation('project', $project), $user);
            journal("Siyahı ilə ödəniş yazıldı, {$payments->count()} nəfər: ".Text::some($payments->map(fn (MoneyOperation $payment) => "{$chosen[$payment->performer_id]->performer->name} (№ {$payment->id})")->all(), 20), $project);
            Notices::wagesPaid($project->id);

            return $payments;
        });
    }

    /**
     * Money that a supplier gives back: for goods that were returned, or what had been paid too much. It comes out of the advance.
     *
     * @param  array{to_account_id: int, amount: string, happened_on: string, document: ?string, form_key: string}  $data
     */
    public function takeBack(Supplier $supplier, Project $project, User $user, array $data): MoneyOperation
    {
        return self::exclusively(function () use ($supplier, $project, $user, $data) {
            if ($known = MoneyOperation::firstWhere('form_key', $data['form_key'])) {
                return $known;
            }
            $advance = Debts::sum(array_column(Debts::totals([$project->id], $supplier->id), 'advance'));
            if ($advance->isLessThan($data['amount'])) {
                throw ValidationException::withMessages(['amount' => 'Bu təchizatçıda həmin layihə üzrə cəmi '.azn($advance).' AZN avans var. Bundan çox qaytarıla bilməz.']);
            }
            $operation = $this->write($user, [...$data, 'kind' => 'supplier_refund', 'supplier_id' => $supplier->id], [['project_id' => $project->id, 'amount' => $data['amount']]]);
            journal("{$operation->title()} yazıldı: {$supplier->name}", $project);

            return $operation;
        });
    }

    /**
     * Money that goes back to the customer: the contract has become smaller, or he had paid too much. It is no expense and works in a closed project, too.
     *
     * @param  array{project_id: int, from_account_id: int, amount: string, happened_on: string, reason: string, form_key: string}  $data
     */
    public function giveBack(Project $project, User $user, array $data): MoneyOperation
    {
        return self::exclusively(function () use ($project, $user, $data) {
            if ($known = MoneyOperation::firstWhere('form_key', $data['form_key'])) {
                return $known;
            }
            $most = Settled::lowest($project->id, $data['happened_on']);
            if ($most->isLessThan($data['amount'])) {
                throw ValidationException::withMessages(['amount' => $most->isPositive() ? 'Sifarişçidən bu günə qədər cəmi '.azn($most).' AZN gəlib. Bundan çox qaytarmaq olmaz.' : 'Bu günə qədər sifarişçidən bu layihə üçün pul gəlməyib.']);
            }
            $operation = $this->write($user, [...$data, 'kind' => 'customer_refund', 'project_id' => $project->id]);
            journal("{$operation->title()} yazıldı. Səbəb: {$operation->reason}", $project);

            return $operation;
        });
    }

    /** @return array<string, BigDecimal> what is still to be paid by "invoice-project", the oldest first */
    public static function payable(int $supplierId, array $projectIds): array
    {
        $open = [];
        foreach (Debts::open(Debts::totals($projectIds, $supplierId)) as $debt) {
            foreach ($debt->left as $invoice => $left) {
                if ($left->isPositive()) {
                    $open["{$invoice}-{$debt->projectId}"] = $left;
                }
            }
        }
        $order = DB::table('invoices')->whereIn('id', array_map(intval(...), array_keys($open)))->orderBy('dated_on')->orderBy('id')->pluck('id')->flip();
        uksort($open, fn (string $a, string $b) => [$order[(int) $a], $a] <=> [$order[(int) $b], $b]);

        return $open;
    }

    private function mustFit(array $rows, array $open, BigDecimal $amount): void
    {
        if (array_diff_key($rows, $open)) {
            throw ValidationException::withMessages(['project' => 'Seçdiyiniz invoyslardan biri artıq ödənilib və ya ləğv edilib. Siyahını yoxlayın və yenidən yazın.']);
        }
        $problems = [];
        foreach ($rows as $key => $part) {
            if ($open[$key]->isLessThan($part)) {
                $problems["rows.{$key}"] = 'Bu invoys üzrə cəmi '.azn($open[$key]).' AZN qalıb.';
            }
        }
        $sum = Debts::sum($rows);
        if ($sum->isGreaterThan($amount)) {
            $problems['amount'] = 'Aşağıda invoyslara cəmi '.azn($sum).' AZN yazılıb. Bu, ödənişin məbləğindən çoxdur.';
        }
        if ($problems) {
            throw ValidationException::withMessages($problems);
        }
    }

    private function onlyProject(array $allocations): ?Project
    {
        $ids = array_unique(array_column($allocations, 'project_id'));

        return count($ids) === 1 ? Project::find($ids[0]) : null;
    }

    /**
     * @param  array{project_id: int, estimate_line_id: ?int, category_id: int, payee: string, amount: string, spent_on: string, included?: ?string, form_key: string}  $data  included: the answer that it is not what the price of a machine holds, see Machines::included()
     * @param  ?int  $accountId  what it was paid from, null while it is not paid
     */
    public function addExpense(Project $project, User $user, array $data, ?int $accountId, ?UploadedFile $file): Expense
    {
        return self::exclusively(function () use ($project, $user, $data, $accountId, $file) {
            if ($known = Expense::firstWhere('form_key', $data['form_key'])) {
                return $known;
            }
            // The other way round, see mustBeNoExpense().
            if ($payment = MoneyOperation::with('performer')->where('form_key', $data['form_key'])->whereDoesntHave('reversal')->first()) {
                throw ValidationException::withMessages(['project' => "Bu pul artıq ödəniş kimi yazılıb: {$payment->title()}, {$payment->performer?->name}. Səhvdirsə, əvvəlcə onu geri alın."]);
            }
            if ($project->refresh()->isClosed()) {
                throw ValidationException::withMessages(['project' => Project::CLOSED]);
            }
            $category = ExpenseCategory::findOrFail($data['category_id']);
            if (($question = Machines::included($project, $category->covers, $data['spent_on'])) !== null && ($data['included'] ?? null) !== $question->mark) {
                throw ValidationException::withMessages(['included' => $question->text]);
            }
            $expense = Expense::create([...array_diff_key($data, ['included' => 0]), 'project_id' => $project->id, 'user_id' => $user->id]);
            journal("{$expense->title()} yazıldı: {$category->name}, {$expense->payee}", $project);
            if ($accountId !== null) {
                $this->settle($expense, $user, ['from_account_id' => $accountId, 'amount' => $data['amount'], 'happened_on' => $data['spent_on']], dayField: 'spent_on');
            }
            Attachment::keep($file, $expense, $user);

            return $expense;
        });
    }

    /** @param array{from_account_id: int, amount: string, happened_on: string, document: ?string, form_key: string} $data */
    public function payExpense(Expense $expense, User $user, array $data): MoneyOperation
    {
        return self::exclusively(function () use ($expense, $user, $data) {
            if ($known = MoneyOperation::firstWhere('form_key', $data['form_key'])) {
                return $known;
            }
            if ($expense->refresh()->cancelled_at) {
                throw ValidationException::withMessages(['project' => 'Bu xərc ləğv edilib. Onu ödəmək olmaz.']);
            }
            $left = BigDecimal::of($expense->amount)->minus(Debts::paidExpenses(expenseId: $expense->id)[$expense->id] ?? 0);
            if ($left->isLessThan($data['amount'])) {
                throw ValidationException::withMessages(['amount' => $left->isZero() ? 'Bu xərc artıq tam ödənilib.' : 'Bu xərc üzrə cəmi '.azn($left).' AZN borc qalıb.']);
            }

            return $this->settle($expense, $user, $data);
        });
    }

    private function settle(Expense $expense, User $user, array $data, string $dayField = 'happened_on'): MoneyOperation
    {
        $operation = $this->write($user, [...$data, 'kind' => 'expense_payment', 'project_id' => $expense->project_id], [['expense_id' => $expense->id, 'project_id' => $expense->project_id, 'amount' => $data['amount']]], $dayField);
        journal("{$operation->title()} yazıldı: {$expense->title()}, {$expense->payee}", $expense->project);

        return $operation;
    }

    /** @return bool false if the same file is there already */
    public function attach(Expense $expense, UploadedFile $file, User $user): bool
    {
        return self::exclusively(function () use ($expense, $file, $user) {
            if ($expense->refresh()->cancelled_at) {
                throw ValidationException::withMessages(['project' => 'Bu xərc ləğv edilib. Ona fayl əlavə edilmir.']);
            }
            if ($added = Attachment::keep($file, $expense, $user)) {
                journal("{$expense->title()}: fayl əlavə edildi: {$file->getClientOriginalName()}", $expense->project);
            }

            return $added;
        });
    }

    public function cancelExpense(Expense $expense, string $reason): void
    {
        self::exclusively(function () use ($expense, $reason) {
            $refuse = fn (string $key, string $text) => throw ValidationException::withMessages([$key => $text]);
            if ($expense->refresh()->cancelled_at) {
                $refuse('project', 'Bu xərc artıq ləğv edilib.');
            }
            if ($expense->project->isClosed()) {
                $refuse('project', Project::CLOSED);
            }
            if (isset(Debts::paidExpenses(expenseId: $expense->id)[$expense->id])) {
                $refuse('project', 'Bu xərc ödənilib. Əvvəlcə ödənişi geri alın, sonra xərci ləğv edin.');
            }
            $expense->forceFill(['cancelled_at' => now(), 'cancel_reason' => $reason])->save();
            journal("{$expense->title()} ləğv edildi: {$reason}", $expense->project);
        });
    }

    /** The first operation stays as it is. The money goes back today, and what it paid for is owed again. */
    public function reverse(MoneyOperation $operation, string $reason, User $user): MoneyOperation
    {
        return self::exclusively(function () use ($operation, $reason, $user) {
            if ($operation->reverses_id !== null || $operation->reversal()->exists()) {
                throw ValidationException::withMessages(['project' => 'Bu əməliyyat artıq geri alınıb.']);
            }
            $debts = fn (): array => $operation->kind === 'supplier_payment' ? Debts::load($operation->allocations->pluck('project_id')->unique()->all(), $operation->supplier_id) : [];
            $before = $debts();
            try {
                $back = $this->write($user, [
                    ...$operation->only(['kind', 'project_id', 'supplier_id', 'performer_id', 'purpose', 'amount']), 'from_account_id' => $operation->to_account_id, 'to_account_id' => $operation->from_account_id,
                    'happened_on' => today()->format('Y-m-d'), 'reason' => $reason, 'reverses_id' => $operation->id,
                ]);
            } catch (ValidationException $refusal) {
                // The form has nothing but the reason to show the text at.
                throw ValidationException::withMessages(['reason' => collect($refusal->errors())->flatten()->all()]);
            }
            // What has come back came out of an advance. If this payment was that advance, its money is here already.
            if (array_filter($debts(), fn (SupplierDebt $debt, string $of) => $debt->paid->isNegative() || $debt->short->isGreaterThan($before[$of]->short), ARRAY_FILTER_USE_BOTH)) {
                throw ValidationException::withMessages(['reason' => 'Təchizatçı bu pulun bir hissəsini artıq qaytarıb. Əvvəlcə qaytarılan pulu geri alın.']);
            }
            if ($operation->kind === 'customer_income' && Settled::lowest($operation->project_id, today()->format('Y-m-d'))->isNegative()) {
                throw ValidationException::withMessages(['reason' => 'Bu pulun bir hissəsi sifarişçiyə qaytarılıb. Əvvəlcə qaytarılan pulu geri alın.']);
            }
            if ($operation->supplier_id) {
                Notices::payments($operation->supplier_id);
            }
            if ($operation->performer_id) {
                Notices::wagesPaid($operation->project_id);
            }
            journal("{$operation->title()} geri alındı: {$reason}", $operation->project ?? $this->onlyProject($operation->allocations->toArray()));

            return $back;
        });
    }
}
