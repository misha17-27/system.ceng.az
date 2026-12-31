<?php

namespace Tests;

use App\Http\Controllers\DealController;
use App\Models\Account;
use App\Models\Accrual;
use App\Models\Approval;
use App\Models\ApprovalItem;
use App\Models\ApprovalRule;
use App\Models\Attendance;
use App\Models\Contract;
use App\Models\Customer;
use App\Models\DailyReport;
use App\Models\Deal;
use App\Models\Drawing;
use App\Models\DrawingLine;
use App\Models\Estimate;
use App\Models\EstimateLine;
use App\Models\Expense;
use App\Models\ExtraMaterial;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\Machine;
use App\Models\MaterialRequestLine;
use App\Models\MoneyOperation;
use App\Models\Offer;
use App\Models\Performer;
use App\Models\Preparation;
use App\Models\PreparationTemplate;
use App\Models\Project;
use App\Models\PurchaseOrder;
use App\Models\Receipt;
use App\Models\ScheduleTask;
use App\Models\SiteVisit;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\Task;
use App\Models\Tender;
use App\Models\Transfer;
use App\Models\User;
use App\Support\Drawing\DrawingCheck;
use App\Support\Drawing\Gap;
use App\Support\Labour\Accruing;
use App\Support\Labour\Performers;
use App\Support\Labour\Salary;
use App\Support\Money\Cash;
use App\Support\Money\Debts;
use App\Support\Money\Money;
use App\Support\Money\SupplierDebt;
use App\Support\Money\Wages;
use App\Support\Notices;
use App\Support\Report\Progress;
use App\Support\Role;
use App\Support\Schedule\PlannedWork;
use App\Support\Schedule\Schedule;
use App\Support\Supply\ItemStock;
use App\Support\Supply\Need;
use App\Support\Supply\Supply;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use DOMDocument;
use DOMXPath;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;

/** A project with an estimate, one person for every role, and the steps a material goes through. */
trait BuildsProject
{
    /** The least that is taken for a PDF. */
    protected const PDF = "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF";

    protected Project $project;

    protected Supplier $supplier;

    /** @var array<string, User> by role; "pricer" is a storekeeper who may see purchase prices */
    protected array $people = [];

    protected function buildProject(): void
    {
        Storage::fake('local');
        foreach (Role::cases() as $role) {
            $this->people[$role->value] = $this->person($role->value, [$role]);
        }
        $this->people['pricer'] = $this->person('pricer', [Role::Storekeeper], costs: true);
        $this->project = $this->makeProject('Məktəb');
        $this->project->members()->attach(array_column($this->people, 'id'));
        $this->supplier = Supplier::create(['name' => 'Metal MMC']);
    }

    protected function person(string $name, array $roles, bool $costs = false): User
    {
        $user = new User(['full_name' => ucfirst($name), 'username' => $name]);
        $user->password = 'Korpu-tikinti-77';
        $user->can_view_costs = $costs;
        $user->save();
        $user->setRoles(array_column($roles, 'value'));

        return $user;
    }

    /** Not every action counts the warnings again, see Project::exclusively(). Whatever has been done today, the people must have been told what would be counted now. */
    protected function assertWarningsAreTrue(): void
    {
        foreach (Project::whereNotIn('status', [...array_keys(Project::TENDERS)])->whereDate('reminded_on', today())->get() as $project) {
            $told = fn (): array => DB::table('notifications')->where('project_id', $project->id)->whereIn('type', Notices::WARNINGS)->orderBy('type')->orderBy('subject')->orderBy('notifiable_id')->get(['type', 'subject', 'notifiable_id', 'data'])->map(fn (object $row) => (array) $row)->all();
            $before = $told();
            Notices::warnings($project);
            $this->assertSame($before, $told());
        }
    }

    protected function makeProject(string $name): Project
    {
        $customer = Customer::firstOrCreate(['name' => 'Sifarişçi MMC', 'sector' => 'private']);
        $project = Project::create(['name' => $name, 'customer_id' => $customer->id, 'status' => 'active']);
        Estimate::create(['project_id' => $project->id, 'number' => 'S-1', 'vat' => 'ƏDV-siz', 'file' => 'x.xlsx', 'user_id' => $this->people['director']->id]);

        return $project;
    }

    protected function line(string $seq, string $quantity, string $site = 'B01', array $more = [], ?Project $project = null): EstimateLine
    {
        $project ??= $this->project;
        $estimate = $project->estimates()->first();

        return EstimateLine::forceCreate([
            'estimate_id' => $estimate->id, 'site_id' => $project->sites()->firstOrCreate(['code' => $site], ['name' => "Bina {$site}"])->id,
            'position' => $estimate->lines()->count() + 1, 'seq' => $seq, 'section' => 'Dam işləri', 'name' => 'Dam örtüyü', 'kind' => 'both', 'unit' => 'm²',
            'quantity' => $quantity, 'sale_price' => '22', 'purchase_price' => '12', 'labor_price' => '5', ...$more,
        ])->load(['site', 'estimate']);
    }

    protected function switchTo(User|string $user): static
    {
        $this->flushSession();
        $this->actingAs(is_string($user) ? $this->people[$user] : $user);

        return $this;
    }

    /** The hidden mark in the form on this page: which state of the record the person has seen. */
    protected function versionOf(string $url, bool $last = false): ?string
    {
        preg_match_all('/name="version" value="(\w+)"/', $this->get($url)->getContent(), $found);

        return $last ? array_pop($found[1]) : $found[1][0] ?? null;
    }

    /** The card of the project as it stands on the page, some of it typed anew. */
    protected function projectForm(array $typed = [], string $who = 'director'): array
    {
        $card = $this->switchTo($who)->project->refresh();

        return [...$card->only(['name', 'customer_id', 'address', 'status']), ...array_map(fn ($day) => $day?->format('Y-m-d'), $card->only(['starts_on', 'ends_on'])), 'version' => $this->versionOf(route('projects.edit', $card->id)), ...$typed];
    }

    /** Opens the card first, as a person does. */
    protected function saveProject(array $typed, string $who = 'director'): TestResponse
    {
        return $this->put(route('projects.update', $this->project->id), $this->projectForm($typed, $who));
    }

    /** On the page "Təhvil və bağlanış", where the day of today stands already. */
    protected function handOver(?string $day = null, User|string $who = 'director', array $more = []): TestResponse
    {
        return $this->switchTo($who)->post(route('projects.finish', $this->project->id), ['handed_on' => $day ?? today()->format('Y-m-d'), ...$more]);
    }

    protected function takeHandoverBack(string $reason = 'İş davam edir', User|string $who = 'director'): TestResponse
    {
        return $this->switchTo($who)->post(route('projects.unhand', $this->project->id), ['reason' => $reason]);
    }

    /** What the page "Təhvil və bağlanış" says that is not finished or not paid yet, row by row as it is read. @return array<string, ?string> and where each of them leads */
    protected function unfinished(User|string $who = 'director', ?Project $project = null): array
    {
        preg_match_all('/<(a|div) class="row"(?: +href="([^"]*)")?[^>]*>(.*?)<\/\1>/s', $this->switchTo($who)->get(route('projects.finish', $project->id ?? $this->project->id))->assertOk()->getContent(), $rows);

        return array_combine(array_map($this->said(...), $rows[3]), array_map(fn (string $url) => $url === '' ? null : html_entity_decode($url), $rows[2]));
    }

    protected function closeProject(User|string $who = 'director', ?Project $project = null): TestResponse
    {
        $project = ($project ?? $this->project)->refresh();
        // The page says what is left, and the button sends along what the person has read there.
        $mark = $project->isClosed() ? '' : $this->switchTo($who)->versionOf(route('projects.finish', $project->id));

        return $this->switchTo($who)->post(route('projects.close', $project->id), ['version' => $mark]);
    }

    protected function reopenProject(string $reason = 'Zəmanət işi var', User|string $who = 'director'): TestResponse
    {
        return $this->switchTo($who)->post(route('projects.reopen', $this->project->id), ['reason' => $reason]);
    }

    /** Opens the page of the building first, as a person does. */
    protected function renameSite(string $code, string $name, ?Project $project = null, User|string $who = 'manager'): TestResponse
    {
        $project ??= $this->project;
        $page = [$project->id, $project->sites()->where('code', $code)->sole()->id];

        return $this->switchTo($who)->put(route('sites.edit', $page), ['name' => $name, 'version' => $this->versionOf(route('sites.edit', $page))]);
    }

    /** Somebody opens the page of a volume and says that it is not that line of the estimate. */
    protected function unlinkVolume(DrawingLine $line, string $who = 'manager'): TestResponse
    {
        $page = [$line->drawing_id, $line->id];
        $this->switchTo($who);

        return $this->post(route('drawings.line.part', $page), ['version' => $this->versionOf(route('drawings.line.edit', $page), last: true)])->assertSessionHasNoErrors()->assertSessionHas('success');
    }

    /** What another person saves while the next request waits for its turn in the project, or right after it has asked the database for something else. */
    protected function meanwhile(callable $other, string $after = 'update "projects" set "status" = status'): void
    {
        // The first page of a day writes its reminders in a turn of its own. Here that is over already.
        array_map(Notices::ofToday(...), $this->people);
        $done = false;
        DB::listen(function (QueryExecuted $query) use (&$done, $other, $after): void {
            if (! $done && str_starts_with($query->sql, $after)) {
                $done = true;
                $other();
            }
        });
    }

    protected function key(): string
    {
        return (string) Str::uuid();
    }

    protected function requestForm(EstimateLine|ExtraMaterial $item, string $quantity, array $more = []): array
    {
        return ['movqe' => $item->ref(), 'quantity' => $quantity, 'needed_on' => today()->addDays(3)->format('Y-m-d'), 'form_key' => $this->key(), ...$more];
    }

    /** One material, asked for by the foreman. */
    protected function ask(EstimateLine|ExtraMaterial $item, string $quantity, array $more = [], bool $send = true): MaterialRequestLine
    {
        $form = $this->requestForm($item, $quantity, $more);
        $this->switchTo('foreman')->post(route('requests.create', $this->project->id), $form)->assertSessionHasNoErrors();
        $line = MaterialRequestLine::where('form_key', $form['form_key'])->sole();
        if ($send) {
            $this->post(route('requests.send', $line->request_id))->assertSessionHasNoErrors();
        }

        return $line->refresh();
    }

    protected function decide(MaterialRequestLine $line, string $fromStock): TestResponse
    {
        return $this->switchTo('buyer')->post(route('purchases.decide', $line->id), ['stock' => $fromStock]);
    }

    /** @param array<array{MaterialRequestLine, string, ?string}> $lines request line, quantity, price */
    /** Asked for by the site, and all of it is to be bought. */
    protected function decided(EstimateLine|ExtraMaterial $item, string $quantity, array $more = []): MaterialRequestLine
    {
        $line = $this->ask($item, $quantity, $more);
        $this->decide($line, '0')->assertSessionHasNoErrors();

        return $line;
    }

    protected function orderForm(array $lines, array $more = []): array
    {
        $rows = [];
        foreach ($lines as [$line, $quantity, $price]) {
            $rows[$line->id] = ['on' => '1', 'quantity' => $quantity, 'price' => $price];
        }

        return array_replace_recursive(['supplier_id' => $this->supplier->id, 'form_key' => $this->key(), 'action' => 'place', 'lines' => $rows], $more);
    }

    protected function buy(array $lines, array $more = []): PurchaseOrder
    {
        $form = $this->orderForm($lines, $more);
        $this->switchTo('buyer')->post(route('orders.store', $this->project->id), $form)->assertSessionHasNoErrors();

        return PurchaseOrder::where('form_key', $form['form_key'])->sole();
    }

    /** From the request to the placed order in one go. */
    protected function ordered(EstimateLine|ExtraMaterial $item, string $quantity, ?string $price = '10', array $more = []): PurchaseOrder
    {
        return $this->buy([[$this->decided($item, $quantity, $more), $quantity, $price]]);
    }

    protected function startReceipt(?PurchaseOrder $order, string $source = 'company', string $who = 'storekeeper'): Receipt
    {
        $form = ['source' => $source, 'order_id' => $order?->id, 'supplier_id' => $order || $source === 'customer' ? null : $this->supplier->id, 'received_on' => today()->format('Y-m-d'), 'waybill_number' => 'Q-7', 'form_key' => $this->key()];
        $this->switchTo($who)->post(route('receipts.create', $this->project->id), $form)->assertSessionHasNoErrors();

        return Receipt::where('form_key', $form['form_key'])->sole();
    }

    /** @param array<string> $quantities in the order of the lines */
    protected function postReceipt(Receipt $receipt, array $quantities, array $more = []): TestResponse
    {
        $lines = [];
        foreach ($receipt->lines()->get() as $index => $line) {
            $lines[$line->id] = ['quantity' => $quantities[$index] ?? ''];
        }

        return $this->post(route('receipts.save', $receipt->id), ['action' => 'post', 'lines' => $lines, ...$more]);
    }

    protected function receive(PurchaseOrder $order, string ...$quantities): Receipt
    {
        $receipt = $this->startReceipt($order);
        $this->postReceipt($receipt, $quantities)->assertSessionHasNoErrors();

        return $receipt->refresh();
    }

    /** Goods without an order. Only someone who sees purchase prices can type one. */
    protected function bring(EstimateLine|ExtraMaterial $item, string $quantity, ?string $price = null, string $source = 'company'): Receipt
    {
        $receipt = $this->startReceipt(null, $source, 'pricer');
        $this->post(route('receipts.line', $receipt->id), ['movqe' => $item->ref(), 'quantity' => $quantity, 'price' => $price, 'form_key' => $this->key()])->assertSessionHasNoErrors();
        $this->postReceipt($receipt, [$quantity], ['confirm_over' => '1', 'confirm_unagreed' => '1'])->assertSessionHasNoErrors();

        return $receipt->refresh();
    }

    /** @param string $action ver, qaytar, techizatciya or silinme */
    protected function move(EstimateLine|ExtraMaterial $item, string $action, string $quantity, array $more = []): TestResponse
    {
        // Of general material a project with several buildings asks which one it is for. A test that does not care answers that nobody knows yet.
        if ($this->project->fresh()->shares($item)) {
            $action === 'silinme' ? $more['place'] = ['stock' => 'stock:free', 'site' => 'site:none'][$more['place']] ?? $more['place'] : $more += ['for_site_id' => 'none'];
        }

        return $this->switchTo('storekeeper')->post(route('stock.move', [$this->project->id, $item->ref(), $action]), [
            'owner' => 'company', 'quantity' => $quantity, 'happened_on' => today()->format('Y-m-d'), 'given_by' => 'Anbardar', 'taken_by' => 'Usta Əli', 'form_key' => $this->key(), ...$more,
        ]);
    }

    protected function transferForm(EstimateLine|ExtraMaterial $to, string $quantity, array $more = []): array
    {
        return ['hara' => $to->site->code, 'movqe' => $to->ref(), 'owner' => 'company', 'quantity' => $quantity, 'reason' => 'Orada iş gözləyir', 'happened_on' => today()->format('Y-m-d'), 'form_key' => $this->key(), ...$more];
    }

    /** From one position to another, at once if this person may decide about it. */
    protected function give(EstimateLine|ExtraMaterial $from, EstimateLine|ExtraMaterial $to, string $quantity, array $more = [], string $who = 'manager'): Transfer
    {
        $form = $this->transferForm($to, $quantity, $more);
        $this->switchTo($who)->post(route('transfers.create', [$this->project->id, $from->ref()]), $form)->assertSessionHasNoErrors();

        return Transfer::with(['project', ...Transfer::PLACES])->where('form_key', $form['form_key'])->sole();
    }

    /** An empty report that has only been started. */
    protected function report(string $who = 'foreman', string $site = 'B01', array $more = []): DailyReport
    {
        $form = [
            'site_id' => $this->project->sites()->firstOrCreate(['code' => $site], ['name' => "Bina {$site}"])->id,
            'work_date' => today()->format('Y-m-d'), 'weather' => 'clear', 'workers' => '12', 'form_key' => $this->key(), ...$more,
        ];
        $this->switchTo($who)->post(route('reports.create', $this->project->id), $form)->assertSessionHasNoErrors();

        return DailyReport::where('form_key', $form['form_key'])->sole();
    }

    /**
     * @param  array<array{EstimateLine, string, 2?: array<int, string>}>  $works  position, volume, and who has done how much of it, see workedBy()
     * @param  array<array{EstimateLine|ExtraMaterial, string, 2?: string}>  $materials  position, quantity, owner
     */
    protected function fill(DailyReport $report, array $works, array $materials = []): void
    {
        $this->switchTo(User::findOrFail($report->user_id));
        foreach ($works as $work) {
            $this->post(route('reports.work', $report->id), ['movqe' => $work[0]->ref(), 'quantity' => $work[1], ...isset($work[2]) ? ['rows' => $work[2]] : []])->assertSessionHasNoErrors()->assertRedirect(route('reports.show', $report->id).'#isler');
        }
        foreach ($materials as $material) {
            $this->post(route('reports.material', $report->id), ['movqe' => $material[0]->ref(), 'quantity' => $material[1], 'owner' => $material[2] ?? 'company'])->assertSessionHasNoErrors();
        }
    }

    /** Written and sent. The day matters: a person writes one report a day for a building. */
    protected function reported(array $works, array $materials = [], int $daysAgo = 0, string $who = 'foreman'): DailyReport
    {
        $report = $this->report($who, more: ['work_date' => today()->subDays($daysAgo)->format('Y-m-d')]);
        $this->fill($report, $works, $materials);
        $this->post(route('reports.send', $report->id))->assertSessionHasNoErrors();

        return $report->refresh();
    }

    /** Opens the page first, as a person does. */
    protected function approve(DailyReport $report, string $who = 'manager'): TestResponse
    {
        preg_match('/name="version" value="([^"]+)"/', $this->switchTo($who)->get(route('reports.show', $report->id))->getContent(), $found);

        return $this->post(route('reports.approve', $report->id), ['version' => $found[1] ?? '']);
    }

    protected function percent(): string
    {
        $percent = (new Progress($this->project))->percent();

        return $percent === null ? 'unknown' : (string) $percent;
    }

    protected function invoiceForm(string $total, array $more = []): array
    {
        return ['supplier_id' => $this->supplier->id, 'number' => 'INV-'.Str::random(6), 'dated_on' => today()->format('Y-m-d'), 'total' => $total, 'file' => $this->picture('invoys.jpg'), 'form_key' => $this->key(), ...$more];
    }

    /**
     * An invoice of the supplier, written by finance. The total is what the lines add up to, unless another one is given.
     *
     * @param  array<array{EstimateLine|ExtraMaterial, string, string}>  $lines  position, quantity, price
     */
    protected function invoice(array $lines, array $more = [], bool $post = true): Invoice
    {
        $sum = Debts::sum(array_map(fn (array $line) => BigDecimal::of($line[1])->multipliedBy($line[2])->toScale(2, RoundingMode::HalfUp), $lines));
        $form = $this->invoiceForm((string) $sum->minus($more['discount'] ?? 0)->plus($more['delivery'] ?? 0), $more);
        $this->switchTo('finance')->post(route('invoices.create'), $form)->assertSessionHasNoErrors();
        $invoice = Invoice::where('form_key', $form['form_key'])->sole();
        foreach ($lines as [$item, $quantity, $price]) {
            $project = $item instanceof ExtraMaterial ? $item->project_id : $item->estimate->project_id;
            $this->post(route('invoices.line', [$invoice->id, $project]), ['movqe' => $item->ref(), 'quantity' => $quantity, 'price' => $price, 'form_key' => $this->key()])->assertSessionHasNoErrors();
        }
        if ($post) {
            $this->postInvoice($invoice)->assertSessionHasNoErrors();
        }

        return $invoice->refresh();
    }

    /** Presses the button on the draft as it stands. */
    protected function postInvoice(Invoice $invoice, array $more = []): TestResponse
    {
        $lines = $invoice->lines()->get()->mapWithKeys(fn ($line) => [$line->id => ['quantity' => $line->quantity, 'price' => $line->price]])->all();

        return $this->post(route('invoices.save', $invoice->id), ['action' => 'post', 'lines' => $lines, ...$more]);
    }

    /** "Montaj əlavə et": installation as a line of its own in a draft. */
    protected function addMontage(Invoice $invoice, EstimateLine $work, string $quantity, string $price, array $more = []): InvoiceLine
    {
        $form = ['movqe' => $work->ref(), 'quantity' => $quantity, 'price' => $price, 'form_key' => $this->key(), ...$more];
        $this->switchTo('finance')->post(route('invoices.montage', [$invoice->id, $work->estimate->project_id]), $form)->assertRedirect(route('invoices.show', $invoice->id))->assertSessionHas('success');

        return InvoiceLine::where('form_key', $form['form_key'])->sole();
    }

    /**
     * "Qiymətə montaj da daxildir": how much of the price of goods is their installation. Opens the page first, as a person does.
     *
     * @param  ?string  $amount  null: nobody knows yet
     */
    protected function divide(InvoiceLine $row, ?string $amount, ?string $quantity = null, array $more = [], User|string $who = 'finance'): TestResponse
    {
        $version = $this->switchTo($who)->versionOf($url = route('invoices.split', [$row->invoice_id, $row->id]));

        return $this->from($url)->post($url, ['amount' => $amount, 'quantity' => $quantity, 'version' => $version, 'form_key' => $this->key(), ...$more]);
    }

    /** "Eyni işdir?" on the page of the terms: same, shared or other. */
    protected function sameWork(Deal $deal, InvoiceLine $row, string $answer, User|string $who = 'manager'): TestResponse
    {
        $page = $this->switchTo($who)->get($url = route('deals.show', $deal->id))->assertOk()->getContent();
        preg_match('/name="version" value="(\w+)"/', explode("id=\"montaj-{$row->id}\"", $page, 2)[1] ?? '', $found);

        return $this->from($url)->post(route('deals.montage', [$deal->id, $row->id]), ['answer' => $answer, 'version' => $found[1] ?? '']);
    }

    protected function account(string $name = 'Bank', string $balance = '100000', string $kind = 'bank', int $daysAgo = 30): Account
    {
        return Account::create(['name' => $name, 'kind' => $kind, 'opening_balance' => $balance, 'opened_on' => today()->subDays($daysAgo), 'user_id' => $this->people['director']->id, 'form_key' => $this->key()]);
    }

    protected function paymentForm(Account $account, string $amount, array $more = []): array
    {
        return ['supplier_id' => $this->supplier->id, 'account_id' => $account->id, 'amount' => $amount, 'happened_on' => today()->format('Y-m-d'), 'form_key' => $this->key(), ...$more];
    }

    /** @param array<string, string> $rows by "invoice-project"; none: from the oldest invoice on */
    protected function pay(Account $account, string $amount, array $rows = [], array $more = []): TestResponse
    {
        return $this->switchTo('finance')->post(route('payments.create'), $this->paymentForm($account, $amount, ['rows' => $rows, ...$more]));
    }

    protected function paid(Account $account, string $amount, array $rows = [], array $more = []): MoneyOperation
    {
        $this->pay($account, $amount, $rows, $more)->assertSessionHasNoErrors();

        return MoneyOperation::where('kind', 'supplier_payment')->latest('id')->first();
    }

    /** Work that is done once: where masters have terms, the page asks whose the money is. */
    protected function expenseForm(string $amount, array $more = []): array
    {
        return ['project_id' => $this->project->id, 'category_id' => 1, 'whom' => 'none', 'payee' => 'Usta Əli', 'amount' => $amount, 'spent_on' => today()->format('Y-m-d'), 'form_key' => $this->key(), ...$more];
    }

    protected function spend(string $amount, array $more = []): Expense
    {
        $form = $this->expenseForm($amount, $more);
        $this->switchTo('finance')->post(route('expenses.create'), $form)->assertSessionHasNoErrors();

        return Expense::where('form_key', $form['form_key'])->sole();
    }

    protected function taskForm(string $who = 'foreman', array $more = []): array
    {
        return [
            'title' => 'Dam örtüyünü yoxla', 'assignee_id' => $this->people[$who]->id, 'due_on' => today()->addDays(3)->format('Y-m-d'),
            'site_id' => $this->project->sites()->where('code', 'UM')->value('id'), 'form_key' => $this->key(), ...$more,
        ];
    }

    /** Given out by the manager. */
    protected function task(string $who = 'foreman', array $more = []): Task
    {
        $form = $this->taskForm($who, $more);
        $this->switchTo('manager')->post(route('tasks.create', $this->project->id), $form)->assertSessionHasNoErrors();

        return Task::where('form_key', $form['form_key'])->sole();
    }

    protected function income(Account $account, string $amount, array $more = []): MoneyOperation
    {
        $form = ['project_id' => $this->project->id, 'to_account_id' => $account->id, 'purpose' => 'part', 'amount' => $amount, 'happened_on' => today()->format('Y-m-d'), 'form_key' => $this->key(), ...$more];
        $this->switchTo('finance')->post(route('cash.create', 'daxilolma'), $form)->assertSessionHasNoErrors();

        return MoneyOperation::where('form_key', $form['form_key'])->sole();
    }

    protected function tenderForm(array $more = []): array
    {
        return ['name' => 'Anbar binası', 'customer_id' => $this->project->customer_id, 'responsible_id' => $this->people['estimator']->id, 'form_key' => $this->key(), ...$more];
    }

    /** A private order written down by the manager, with an estimate that has the lines of the example: 100 m², 12 + 5. */
    protected function tender(array $more = [], array $line = []): Project
    {
        $form = $this->tenderForm($more);
        $this->switchTo('manager')->post(route('tenders.create'), $form)->assertSessionHasNoErrors();
        $tender = Tender::where('form_key', $form['form_key'])->sole()->project;
        Estimate::create(['project_id' => $tender->id, 'number' => 'T-1', 'vat' => 'ƏDV-siz', 'file' => 'smeta.xlsx', 'user_id' => $this->people['estimator']->id]);
        $this->line('1', '100', more: ['sale_price' => null, ...$line], project: $tender);

        return $tender;
    }

    /** What the browser sends from the page with prices: all the boxes on it as they stand, some of them typed anew. @param array<int, string> $typed by line of the estimate */
    protected function priceForm(Offer $offer, array $typed = [], string $query = ''): array
    {
        $page = $this->get(route('offers.show', $offer->id).$query)->assertOk()->getContent();
        preg_match_all('/name="rows\[(\d+)\]" value="([^"]*)"/', $page, $rows);
        preg_match_all('/<input type="hidden" name="(version|sehife|q|bina|natamam)" value="([^"]*)">/', $page, $hidden);

        return [...array_combine($hidden[1], $hidden[2]), 'action' => 'keep', 'rows' => array_replace(array_combine($rows[1], $rows[2]), $typed)];
    }

    /** The estimator opens a version, or the one that is in work already, and gives every line the same price. */
    protected function draftOffer(Project $tender, ?string $price = '22'): Offer
    {
        $this->people['estimator']->forceFill(['can_view_costs' => true])->save();
        $this->switchTo('estimator')->post(route('offers.start', $tender->id), ['form_key' => $this->key()])->assertSessionHasNoErrors();
        $offer = $tender->offers()->first();
        if ($price !== null) {
            $form = $this->priceForm($offer);
            $this->post(route('offers.save', $offer->id), [...$form, 'rows' => array_map(fn () => $price, $form['rows'])])->assertSessionHasNoErrors();
        }

        return $offer;
    }

    /** Sent by the estimator and approved by the director. */
    protected function offer(Project $tender, ?string $price = '22'): Offer
    {
        $offer = $this->draftOffer($tender, $price);
        $this->post(route('offers.save', $offer->id), [...$this->priceForm($offer), 'action' => 'send'])->assertSessionHasNoErrors();
        $this->approveOffer($offer)->assertSessionHasNoErrors();

        return $offer->refresh();
    }

    /** Opens the page first, as a person does. */
    protected function approveOffer(Offer $offer): TestResponse
    {
        $version = $this->switchTo('director')->versionOf(route('offers.show', $offer->id));

        return $this->post(route('offers.approve', $offer->id), ['version' => $version]);
    }

    protected function accept(Project $tender, ?Offer $offer = null): void
    {
        $offer ??= $tender->offers()->first();
        $this->switchTo('manager')->post(route('tenders.outcome', $tender->id), ['outcome' => 'accepted', 'offer_id' => $offer->id, 'decided_on' => today()->format('Y-m-d')])->assertSessionHasNoErrors();
    }

    protected function contractForm(array $more = []): array
    {
        return [
            'number' => 'M-15', 'dated_on' => today()->format('Y-m-d'), 'amount' => '2200', 'vat' => 'ƏDV-siz', 'starts_on' => today()->format('Y-m-d'), 'ends_on' => today()->addMonths(6)->format('Y-m-d'),
            'customer_name' => 'Sifarişçi MMC', 'manager_id' => $this->people['manager']->id, 'form_key' => $this->key(), ...$more,
        ];
    }

    /** From the approved offer to the signed contract. */
    protected function contract(Project $tender, array $more = []): Contract
    {
        $this->accept($tender);
        $this->post(route('contracts.create', $tender->id), $this->contractForm($more))->assertSessionHasNoErrors();

        return $tender->refresh()->contract()->sole();
    }

    /** One document that the estimate is checked against. */
    protected function drawing(string $name = 'AR-12 Dam planı', ?Project $project = null, string $who = 'manager'): Drawing
    {
        $project ??= $this->project;
        $this->switchTo($who)->post(route('drawings', $project->id), ['files' => [$this->upload("{$name}.pdf", self::PDF)], 'kind' => 'drawing', 'form_key' => $this->key()])->assertSessionHasNoErrors();

        return Drawing::where('project_id', $project->id)->latest('id')->firstOrFail();
    }

    /**
     * How much of it stands in the document.
     *
     * @param  EstimateLine|string  $what  a line of the estimate, or the name of something that is not in it
     */
    protected function volume(Drawing $drawing, EstimateLine|string $what, ?string $quantity, array $more = []): DrawingLine
    {
        $form = ['quantity' => $quantity, 'unit' => 'm²', 'form_key' => $this->key(), ...is_string($what) ? ['name' => $what, 'site_id' => $drawing->project->sites()->where('code', 'B01')->value('id')] : ['movqe' => $what->ref(), 'unit' => $what->unit], ...$more];
        $this->switchTo('manager')->post(route('drawings.line', $drawing->id), $form)->assertSessionHasNoErrors();

        return DrawingLine::where('form_key', $form['form_key'])->sole();
    }

    protected function gap(EstimateLine|DrawingLine $line, ?Project $project = null): ?Gap
    {
        return (new DrawingCheck($project ?? $this->project))->find($line instanceof EstimateLine ? "s{$line->id}" : "c{$line->root()}");
    }

    protected function decideGap(Gap $gap, string $decision, array $more = [], string $who = 'manager', ?Project $project = null): TestResponse
    {
        return $this->switchTo($who)->post(route('gaps.show', [($project ?? $this->project)->id, $gap->ref]), ['decision' => $decision, 'responsible_id' => $this->people['estimator']->id, 'version' => $gap->mark(), ...$more]);
    }

    protected function visitForm(array $more = []): array
    {
        return ['dated_on' => today()->format('Y-m-d'), 'participants' => 'Əli Həsənov, sifarişçidən Rəşad Quliyev', 'state' => 'Köhnə hasar yarımçıq sökülüb', 'form_key' => $this->key(), ...$more];
    }

    /** Written by the manager. */
    protected function visit(array $more = [], ?Project $project = null): SiteVisit
    {
        $form = $this->visitForm($more);
        $this->switchTo('manager')->post(route('visits.create', ($project ?? $this->project)->id), $form)->assertSessionHasNoErrors();

        return SiteVisit::where('form_key', $form['form_key'])->sole();
    }

    /** What the page with a ready list showed: the list itself, and which of its works the project had. @return array{version: string, here: string} */
    protected function marksOf(PreparationTemplate $template, string $who = 'manager'): array
    {
        preg_match_all('/name="(version|here)" value="(\w+)"/', $this->switchTo($who)->get(route('preparations.pick', [$this->project->id, 'siyahi' => $template->id]))->assertOk()->getContent(), $marks);

        return array_combine($marks[1], $marks[2]);
    }

    protected function preparationForm(string $who = 'foreman', array $more = []): array
    {
        return ['title' => 'Sahənin ətrafına hasar çəkmək', 'area' => 'site', 'responsible_id' => $this->people[$who]->id, 'planned_on' => today()->addDays(3)->format('Y-m-d'), 'form_key' => $this->key(), ...$more];
    }

    /** Planned by the manager. Nobody writes one for a day that is over, so what is late today was written on its last day. */
    protected function preparation(string $who = 'foreman', array $more = []): Preparation
    {
        [$form, $now] = [$this->preparationForm($who, $more), now()];
        if ($isLate = $form['planned_on'] < $now->format('Y-m-d')) {
            $this->travelTo("{$form['planned_on']} 08:00");
        }
        $this->switchTo('manager')->post(route('preparations.create', $this->project->id), $form)->assertSessionHasNoErrors();
        if ($isLate) {
            $this->travelTo($now);
        }

        return Preparation::where('form_key', $form['form_key'])->sole();
    }

    /** Said to be ready by the one who answers for it. */
    protected function finish(Preparation $work, array $more = [], ?string $who = null): TestResponse
    {
        return $this->switchTo($who ?? $work->responsible)->post(route('preparations.move', $work->id), ['action' => 'done', 'done_on' => today()->format('Y-m-d'), 'proof' => 'Hasar çəkilib, foto göndərilib', ...$more]);
    }

    protected function scheduleForm(EstimateLine $line, string $quantity, string $from, string $to, array $more = []): array
    {
        return ['movqe' => $line->ref(), 'title' => $line->name, 'quantity' => $quantity, 'starts_on' => $from, 'ends_on' => $to, 'responsible_id' => $this->people['foreman']->id, 'form_key' => $this->key(), ...$more];
    }

    /** One work of the schedule, written by the manager. It waits to be approved. */
    protected function planned(EstimateLine $line, string $quantity, string $from, string $to, array $more = []): ScheduleTask
    {
        $form = $this->scheduleForm($line, $quantity, $from, $to, $more);
        $this->switchTo('manager')->post(route('schedule.create', $line->estimate->project_id), $form)->assertSessionHasNoErrors();

        return ScheduleTask::where('estimate_line_id', $line->id)->latest('id')->firstOrFail();
    }

    /** Opens the page first, as a person does. */
    protected function approveSchedule(?string $reason = null, string $who = 'manager'): TestResponse
    {
        $version = $this->switchTo($who)->versionOf($url = route('schedule.review', $this->project->id));

        return $this->post($url, ['version' => $version, 'reason' => $reason, 'form_key' => $this->key()]);
    }

    /** From the days to the plan in force in one go. */
    protected function inForce(EstimateLine $line, string $quantity, string $from, string $to, array $more = []): ScheduleTask
    {
        $task = $this->planned($line, $quantity, $from, $to, $more);
        $this->approveSchedule('Yeni iş')->assertSessionHasNoErrors();

        return $task->refresh();
    }

    protected function after(ScheduleTask $task, ScheduleTask $before): TestResponse
    {
        return $this->switchTo('manager')->post(route('schedule.previous', $task->id), ['previous' => $before->id]);
    }

    /** How a work goes today. */
    protected function going(ScheduleTask $task): PlannedWork
    {
        return (new Schedule($task->project()->sole()))->works[$task->id];
    }

    protected function reverse(MoneyOperation $operation, string $reason = 'Səhv yazılıb'): TestResponse
    {
        return $this->switchTo('finance')->post(route('cash.reverse', $operation->id), ['reason' => $reason]);
    }

    protected function debt(?Project $project = null, ?Supplier $supplier = null): SupplierDebt
    {
        [$project, $supplier] = [$project ?? $this->project, $supplier ?? $this->supplier];

        return Debts::load([$project->id], $supplier->id)["{$supplier->id}.{$project->id}"] ?? (new SupplierDebt($supplier->id, $project->id))->settle();
    }

    protected function balance(Account $account): string
    {
        return (string) Cash::balances()[$account->id];
    }

    /** A card without terms. As a rule it comes along with them, see deal(): this is for somebody who stands in the list already. */
    protected function performer(string $name = 'Elşən', string $kind = 'person', array $more = []): Performer
    {
        $this->switchTo('manager');

        return app(Performers::class)->create($this->people['manager'], ['name' => $name, 'kind' => $kind, ...$more]);
    }

    /**
     * What the form of the terms sends. Whoever has a card under this name is chosen out of the list, anybody else is typed in.
     *
     * @param  string  $kind  month, day, volume or fixed
     * @param  ?EstimateLine  $line  what the volume is of. A whole sum may have a line, too
     */
    protected function dealForm(Performer|string $whom, string $kind, ?string $price = null, ?EstimateLine $line = null, array $more = []): array
    {
        $known = is_string($whom) ? Performer::firstWhere('name', $whom) : $whom;

        return [
            'nov' => array_search($kind, DealController::KINDS, true), 'movqe' => $line?->ref() ?? 'yox', ...$known ? ['performer_id' => $known->id] : ['name' => $whom], 'starts_on' => today()->format('Y-m-d'), 'responsible_id' => $this->people['foreman']->id,
            ...match ($kind) {
                'month' => ['month_rule' => 'workdays'], 'day' => [], 'volume' => ['unit' => $line->unit, 'quantity' => ''], 'fixed' => ['title' => 'Darvazanın quraşdırılması'],
            },
            ...$price === null ? [] : ['price' => $price], 'form_key' => $this->key(), ...$more,
        ];
    }

    /** The terms of a master, a crew or a contractor, written by the director: he may write the price as well. */
    protected function deal(Performer|string $whom, string $kind, ?string $price = null, ?EstimateLine $line = null, array $more = [], ?Project $project = null, User|string $who = 'director'): Deal
    {
        $answer = $this->switchTo($who)->post(route('deals.create', $project->id ?? $this->project->id), $this->dealForm($whom, $kind, $price, $line, $more))->assertSessionHasNoErrors()->assertSessionHas('success');

        return Deal::findOrFail(basename($answer->headers->get('Location')));
    }

    /** Somebody whom the foreman has written at the gate: nobody has said yet how he is paid. AttendanceTest presses the page. */
    protected function arrived(Performer|string $whom = 'Elşən', ?string $day = null, ?Project $project = null): Deal
    {
        $deal = Deal::create(['project_id' => $project->id ?? $this->project->id, 'performer_id' => is_string($whom) ? $this->performer($whom)->id : $whom->id, 'starts_on' => $day ?? today(), 'user_id' => $this->people['foreman']->id]);
        $this->mark($deal, $day ?? today()->format('Y-m-d'));

        return $deal->refresh();
    }

    /** A price from a day on. Opens the page first, as a person does. */
    protected function price(Deal $deal, string $price, ?string $from = null, array $more = [], User|string $who = 'director'): TestResponse
    {
        $version = $this->switchTo($who)->versionOf(route('deals.show', $deal->id));

        return $this->post(route('deals.price', $deal->id), ['price' => $price, 'from' => $from ?? today()->format('Y-m-d'), 'version' => $version, ...$more]);
    }

    /** "İşdən çıxıb", pressed by the foreman. */
    protected function leave(Deal $deal, ?string $day = null, User|string $who = 'foreman'): TestResponse
    {
        return $this->switchTo($who)->from(route('deals.show', $deal->id))->post(route('deals.leave', $deal->id), ['day' => $day ?? today()->format('Y-m-d')]);
    }

    /**
     * "Kim gəlib?": who was there, on one day or on all working days up to another one. Written at once: AttendanceTest presses the page.
     *
     * @param  string  $share  "1", "0.5" or "0"
     * @param  ?int  $people  only of a crew
     */
    protected function mark(Performer|Deal $whom, string $from, ?string $to = null, string $share = '1', ?int $people = null, ?Project $project = null): void
    {
        [$who, $where] = $whom instanceof Deal ? [$whom->performer_id, $whom->project_id] : [$whom->id, $project->id ?? $this->project->id];
        for ($day = Carbon::parse($from); $day->lte($to ?? $from); $day->addDay()) {
            if ($to === null || ! $day->isSunday()) {
                Attendance::updateOrCreate(['project_id' => $where, 'performer_id' => $who, 'work_date' => $day->copy()], ['share' => $share, 'people' => $people, 'user_id' => $this->people['foreman']->id]);
            }
        }
    }

    /**
     * "Bu işi kim görüb?" of a report that is not approved yet: the foreman writes the volume once more, and beside it who has done how much. If the report was sent already, he gets it back for that.
     *
     * @param  array<int, string>  $volumes  by the number of the terms; "0" says that he did not do it. What was said about others stays
     */
    protected function workedBy(DailyReport $report, array $volumes): void
    {
        if ($isSent = $report->refresh()->status === 'sent') {
            $this->switchTo('director')->post(route('reports.back', $report->id), ['reason' => 'İşi kim görüb?'])->assertSessionHasNoErrors();
        }
        foreach (Deal::findMany(array_keys($volumes))->groupBy('estimate_line_id') as $line => $deals) {
            $work = $report->works()->with(['line', 'labours'])->where('estimate_line_id', $line)->sole();
            $this->fill($report, [[$work->line, (string) $work->whole(), array_intersect_key($volumes, $deals->keyBy('id')->all()) + $work->labours->pluck('quantity', 'deal_id')->all()]]);
        }
        if ($isSent) {
            $this->post(route('reports.send', $report->id))->assertSessionHasNoErrors();
        }
        $report->refresh();
    }

    /**
     * A report of one work, sent and approved: whoever did it has earned his pay with that.
     *
     * @param  array<int, string>  $volumes  see workedBy(). Without them nobody was asked about
     */
    protected function accepted(EstimateLine $line, string $quantity, array $volumes = [], int $daysAgo = 0): DailyReport
    {
        $report = $this->reported([[$line, $quantity, ...$volumes ? [$volumes] : []]], daysAgo: $daysAgo);
        $this->approve($report)->assertSessionHasNoErrors();

        return $report->refresh();
    }

    /** "Hesabla": written by hand by the manager. A whole sum has no quantity. The page itself is in AccrualPagesTest. */
    protected function accrue(Deal $deal, ?string $quantity = null, array $more = [], User|string $who = 'manager'): Accrual
    {
        $this->switchTo($who);

        return app(Accruing::class)->byHand($deal, auth()->user(), ['quantity' => $quantity, 'day' => today()->format('Y-m-d'), 'form_key' => $this->key(), ...$more]);
    }

    /** A card in the common list, without a page: as a rule it comes along with the machine, see came(). */
    protected function machine(string $kind = 'Ekskavator', ?string $number = '10-AB-123', bool $isOwn = false): Machine
    {
        return Machine::create(['kind' => $kind, 'number' => $number, 'is_own' => $isOwn, 'user_id' => $this->people['foreman']->id]);
    }

    /**
     * What the form "Texnika gəldi" sends. Without a card it is a new machine, or the one that has this number already.
     *
     * @param  Performer|string|null  $owner  null: it is ours. Whoever has a card under this name is chosen out of the list, anybody else is typed in
     */
    protected function machineForm(Machine|string $what = 'Ekskavator', Performer|string|null $owner = 'Elçin Quliyev', array $more = []): array
    {
        $known = is_string($owner) ? Performer::firstWhere('name', $owner) : $owner;

        return [
            ...$what instanceof Machine ? [] : ['kind' => $what, 'number' => '10-AB-123'], ...$what instanceof Machine && $what->is_own ? [] : ($owner === null || $known ? ['whose' => $known->id ?? 'own'] : ['name' => $owner]),
            'came_on' => today()->format('Y-m-d'), 'came_at' => '08:00', 'responsible_id' => $this->people['foreman']->id, 'form_key' => $this->key(), ...$more,
        ];
    }

    /** "Texnika gəldi", pressed by the foreman at the gate. Nobody has written the price yet, see price(). */
    protected function came(Machine|string $what = 'Ekskavator', Performer|string|null $owner = 'Elçin Quliyev', array $more = [], ?Project $project = null, User|string $who = 'foreman'): Deal
    {
        $url = route('deals.machine', [$project->id ?? $this->project->id, ...$what instanceof Machine ? ['texnika' => $what->id] : []]);
        // Whoever writes it answers for it himself, unless he chooses somebody else.
        $answer = $this->switchTo($who)->post($url, $this->machineForm($what, $owner, ['responsible_id' => auth()->id(), ...$more]))->assertSessionHasNoErrors()->assertSessionHas('success');

        return Deal::with('machine')->findOrFail(basename($answer->headers->get('Location')));
    }

    /** "Getdi". */
    protected function left(Deal $deal, ?string $day = null, string $time = '18:00', User|string $who = 'foreman'): TestResponse
    {
        return $this->switchTo($who)->from(route('deals.show', $deal->id))->post(route('deals.leave', $deal->id), ['gone_on' => $day ?? today()->format('Y-m-d'), 'gone_at' => $time]);
    }

    /** The terms of a machine, put right by the manager. Opens the page first, as a person does. */
    protected function rewriteMachine(Deal $deal, array $typed, User|string $who = 'manager'): TestResponse
    {
        $url = route('deals.edit', $deal->id);

        return $this->put($url, [...$this->formOn($this->switchTo($who)->get($url), $url), ...$typed]);
    }

    /** "Texnika" of a report that is not sent yet. @param array<int, string> $times by the number of the terms */
    protected function machineTime(DailyReport $report, array $times): TestResponse
    {
        return $this->switchTo(User::findOrFail($report->user_id))->from(route('reports.machines', $report->id))->post(route('reports.machines', $report->id), ['rows' => $times]);
    }

    /** A report about nothing but machines, sent and approved: whoever rents them out has earned his pay with that. @param array<int, string> $times see machineTime() */
    protected function worked(array $times, int $daysAgo = 0, string $site = 'B01', string $who = 'foreman'): DailyReport
    {
        $report = $this->report($who, $site, ['work_date' => today()->subDays($daysAgo)->format('Y-m-d')]);
        $this->machineTime($report, $times)->assertSessionHasNoErrors();
        $this->post(route('reports.send', $report->id))->assertSessionHasNoErrors();
        $this->approve($report)->assertSessionHasNoErrors();

        return $report->refresh();
    }

    /**
     * "Hamısını təsdiqlə" on the list of salaries as it stands. SalariesTest presses the page.
     *
     * @param  string  $month  any day of it
     * @param  list<int>  $ticked  terms that need a tick of their own
     */
    protected function confirmSalaries(string $month, bool $unmarkedWorked = false, array $ticked = [], ?Project $project = null, User|string $who = 'manager'): object
    {
        [$project, $month] = [$project ?? $this->project, Carbon::parse($month)];
        $this->switchTo($who);

        return app(Salary::class)->confirm($project, auth()->user(), $month, $ticked, $unmarkedWorked, Salary::version(Salary::of($project->id, $month)));
    }

    /**
     * "Siyahı ilə ödə", as finance sends it. Opens the page first, as a person does.
     *
     * @param  array<int, string>  $sums  typed beside the masters, by their number
     */
    protected function payList(Account $account, array $sums, array $more = [], ?Project $project = null): TestResponse
    {
        $url = route('payments.list', $project->id ?? $this->project->id);
        $version = $this->switchTo('finance')->versionOf($url);

        return $this->from($url)->post($url, ['version' => $version, 'rows' => $sums, 'account_id' => $account->id, 'happened_on' => today()->format('Y-m-d'), 'form_key' => $this->key(), ...$more]);
    }

    /** Paid by finance, without the page. More than the debt has to be confirmed. */
    protected function payPerformer(Performer|Deal $whom, Account $account, string $amount, array $more = [], bool $isConfirmed = false, ?Project $project = null): MoneyOperation
    {
        [$performer, $project] = $whom instanceof Deal ? [$whom->performer, $whom->project] : [$whom, $project ?? $this->project];
        $this->switchTo('finance');

        return app(Money::class)->payPerformer($performer, $project, auth()->user(), ['from_account_id' => $account->id, 'amount' => $amount, 'happened_on' => today()->format('Y-m-d'), 'document' => null, 'form_key' => $this->key(), ...$more], $isConfirmed);
    }

    protected function wages(?Project $project = null): Wages
    {
        return new Wages([$project->id ?? $this->project->id]);
    }

    /** What stands beside a master in a project: accrued, paid, debt, advance. */
    protected function owed(Performer|Deal $whom, ?Project $project = null): array
    {
        [$who, $where] = $whom instanceof Deal ? [$whom->performer_id, $whom->project_id] : [$whom->id, $project->id ?? $this->project->id];
        $sums = (new Wages([$where]))->debt($who, $where);

        return array_map(strval(...), [$sums->accrued, $sums->paid, $sums->debt, $sums->advance]);
    }

    protected function approvalForm(EstimateLine|ExtraMaterial $item, string $quantity, array $more = []): array
    {
        return ['movqe' => $item->ref(), 'quantity' => $quantity, 'product' => 'Kafel', 'brand' => 'Marazzi', 'model' => 'X-200', 'decide_by' => today()->addDays(7)->format('Y-m-d'), 'form_key' => $this->key(), ...$more];
    }

    /** What the customer will be asked, written by the buyer. */
    protected function askCustomer(EstimateLine|ExtraMaterial $item, string $quantity = '100', array $more = [], string $who = 'buyer'): Approval
    {
        $form = $this->approvalForm($item, $quantity, $more);
        $project = $item instanceof ExtraMaterial ? $item->project_id : $item->estimate->project_id;
        $this->switchTo($who)->post(route('approvals.create', $project), $form)->assertSessionHasNoErrors();

        return Approval::where('form_key', $form['form_key'])->sole();
    }

    /** The manager opens the page, as a person does, and sends it. */
    protected function sendToCustomer(Approval $approval, string $who = 'manager'): Approval
    {
        $version = $this->switchTo($who)->versionOf(route('approvals.show', $approval->id));
        $this->post(route('approvals.send', $approval->id), ['version' => $version])->assertSessionHasNoErrors();

        return $approval->refresh();
    }

    /** What the representative presses in the cabinet. */
    protected function customerSays(Approval $approval, string $answer = 'approved', array $more = [], User|string $who = 'customer'): TestResponse
    {
        return $this->switchTo($who)->post(route('cabinet.approval', [$approval->project_id, $approval->id]), ['answer' => $answer, ...$more]);
    }

    /** From the question to the agreement in one go. */
    protected function agreed(EstimateLine|ExtraMaterial $item, string $quantity = '100', array $more = []): Approval
    {
        $this->represent('customer');
        $approval = $this->sendToCustomer($this->askCustomer($item, $quantity, $more));
        $this->customerSays($approval)->assertSessionHasNoErrors();

        return $approval->refresh();
    }

    /** The next version of a question, which waits to be sent. @param array $more what is different from the last one */
    protected function askAgain(Approval $approval, array $more = [], string $who = 'buyer'): Approval
    {
        $this->switchTo($who)->post(route('approvals.renew', $approval->id))->assertSessionHasNoErrors();
        $next = $approval->versions()->first()->load(['items', 'options']);
        [$first, $product] = [$next->items->first(), $next->options->first()];
        $this->put($url = route('approvals.edit', $next->id), [
            'version' => $this->versionOf($url), 'quantity' => $first->quantity, 'lines' => $next->items->slice(1)->mapWithKeys(fn (ApprovalItem $row) => [$row->ref() => ['on' => '1', 'quantity' => $row->quantity]])->all(),
            'product' => $product->name, 'brand' => $product->brand, 'model' => $product->model, 'agreed_price' => $product->price, 'decide_by' => today()->addDays(7)->format('Y-m-d'), ...$more,
        ])->assertSessionHasNoErrors();

        return $next->refresh();
    }

    /** These of the customer's people may answer in the project, and nobody else. */
    protected function represent(User|string ...$people): void
    {
        $this->representIn($this->project, ...$people);
    }

    /** What the customer has to agree to and who may agree to another price are saved with the same button, and stay as they are. */
    protected function representIn(Project $project, User|string ...$people): void
    {
        $version = $this->switchTo('manager')->versionOf($url = route('approvals.rules', $project->id));
        $rules = $project->approvalRules()->get();
        $this->post($url, [
            'version' => $version, 'named' => '1', 'people' => array_map(fn (User|string $person) => (is_string($person) ? $this->people[$person] : $person)->id, $people), 'agreed' => $project->representatives('may_agree')->modelKeys(),
            'ticked' => $rules->pluck('section')->filter()->values()->all(), ...$rules->contains(fn (ApprovalRule $rule) => $rule->isWhole()) ? ['whole' => '1'] : [],
        ])->assertSessionHasNoErrors();
    }

    /** A question that nobody has sent yet is deleted by the button on its page. */
    protected function dropQuestion(Approval $approval, string $who = 'buyer'): TestResponse
    {
        $version = $this->switchTo($who)->versionOf(route('approvals.show', $approval->id));

        return $this->delete(route('approvals.drop', [$approval->project_id, $approval->id]), ['version' => $version]);
    }

    /** The customer wants to agree to what is bought for these sections of the estimate, or, without sections, for the whole project. */
    protected function demandApproval(string ...$sections): void
    {
        $version = $this->switchTo('manager')->versionOf($url = route('approvals.rules', $this->project->id));
        $this->post($url, ['version' => $version, ...$sections ? ['ticked' => $sections] : ['whole' => '1']])->assertSessionHasNoErrors();
    }

    /** The movement an approved daily report makes, without the report. */
    protected function useOnSite(EstimateLine|ExtraMaterial $item, string $quantity, string $owner = 'company'): void
    {
        $movement = new StockMovement(['project_id' => $this->project->id, 'owner' => $owner, 'kind' => 'use', 'from_place' => 'site', 'quantity' => $quantity, 'user_id' => $this->people['director']->id, 'happened_on' => today()]);
        $movement->setItem($item)->save();
    }

    protected function stock(EstimateLine|ExtraMaterial $item): ItemStock
    {
        return Supply::stockOf($item, $item instanceof ExtraMaterial ? $item->project_id : $item->estimate->project_id);
    }

    protected function need(EstimateLine|ExtraMaterial $item): Need
    {
        return Supply::needs($this->project, [$item])[$item->ref()];
    }

    /** @param array<string> $expected @param array<?BigDecimal> $actual */
    protected function assertNumbers(array $expected, array $actual): void
    {
        $this->assertSame($expected, array_map(fn (?BigDecimal $number) => $number === null ? 'unknown' : (string) $number->strippedOfTrailingZeros()->toScale(max(0, $number->strippedOfTrailingZeros()->getScale())), $actual));
    }

    /** An operation that has no page yet, or one that somebody calls past it, says no at this box and with these words. */
    protected function assertRefused(string $field, string $text, callable $work): void
    {
        try {
            $work();
        } catch (ValidationException $refusal) {
            $this->assertSame([$field => [$text]], $refusal->errors());

            return;
        }
        $this->fail("Nothing was refused: {$text}");
    }

    /** What the browser sends with a form of the page if nobody changes anything in it. @return array<string, mixed> */
    protected function formOn(TestResponse $page, string $action): array
    {
        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="UTF-8">'.$page->assertOk()->getContent(), LIBXML_NOERROR);
        $path = new DOMXPath($document);
        $form = $path->query("//form[@action='{$action}']")->item(0);
        $this->assertNotNull($form, "The page has no form that goes to {$action}.");
        $sent = [];
        foreach ($path->query('.//input[@name][not(@disabled)] | .//select[@name] | .//textarea[@name]', $form) as $field) {
            if (in_array($field->getAttribute('type'), ['checkbox', 'radio'], true) && ! $field->hasAttribute('checked')) {
                continue;
            }
            $value = match ($field->nodeName) {
                'select' => ($path->query('.//option[@selected]', $field)->item(0) ?? $path->query('.//option', $field)->item(0))->getAttribute('value'),
                'textarea' => $field->textContent,
                default => $field->getAttribute('value'),
            };
            $sent[] = urlencode($field->getAttribute('name')).'='.urlencode($value);
        }
        parse_str(implode('&', $sent), $fields);

        return $fields;
    }

    /** What a person reads on the page: without tags, and with ordinary spaces. */
    protected function said(TestResponse|string $page): string
    {
        $page = is_string($page) ? $page : preg_replace('/^.*<main[^>]*>/s', '', $page->getContent());

        return trim(preg_replace('/[\s\x{00A0}]+/u', ' ', html_entity_decode(preg_replace(['/<script.*?<\/script>/s', '/<[^>]*>/'], ' ', $page), ENT_QUOTES)));
    }

    /** The browser goes straight to one part of the page, so what has been done must be said in that part, and only there. */
    protected function assertSaidIn(string $part, string $text, TestResponse $answer): void
    {
        $this->assertStringEndsWith("#{$part}", $url = $answer->headers->get('Location'));
        $page = $this->get($url)->assertOk()->getContent();
        $section = explode('</section>', explode("<section id=\"{$part}\"", $page, 2)[1] ?? '', 2)[0];
        $this->assertSame([1, 1], [substr_count($section, e($text)), substr_count($page, e($text))], $text);
    }

    /** A real file: Laravel's fake ones report the type by name, and here the content must decide. */
    protected function upload(string $name, string $content): UploadedFile
    {
        $path = $this->tempFile();
        file_put_contents($path, $content);

        return new UploadedFile($path, $name, null, null, true);
    }

    protected function picture(string $name = 'foto.jpg'): UploadedFile
    {
        ob_start();
        imagejpeg(imagecreatetruecolor(8, 8));

        return $this->upload($name, ob_get_clean());
    }
}
