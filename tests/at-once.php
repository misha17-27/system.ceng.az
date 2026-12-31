<?php

/**
 * Works in a process of its own, so that two people really press the button at the same moment.
 * Usage: php at-once.php <folder for signals> <own number> <project> <user> issue <quantity>:<position>[:<form key>] ...
 *        php at-once.php <folder for signals> <own number> <project> <user> staff <whose card>:<tick> ...
 *        ... person <login of a new staff member>, list <name of a new ready list>
 *        php at-once.php <folder for signals> <own number> <project> <user> approve <report> ...
 *        ... pay <amount>:<account>[:<form key>], refund <amount>:<account>, repay <amount>:<account> (to the customer), settle <amount>:<account>:<expense>, post <invoice>, reverse <operation>, return <quantity>:<receipt line>
 *        ... offer <tender>, agree <offer>, decide <tender>:<outcome>, sign <tender>[:<form key>], renew <draft of an estimate>, key <form key>, card <staff member>:<tick>
 *        ... plan <quantity>:<line>, enforce <project>, attach <receipt> (the file is photo.jpg in the folder for signals)
 *        ... come <receipt> (posts it), pour <quantity>:<receipt line> (used up at once), turn <receipt> (cancels it)
 *        ... open <form key> (a new project), tender <form key>
 *        ... order <quantity>:<request line>, answer <question to the customer>:<answer, or "cancelled">
 *        ... give <quantity>:<from line>:<to line>[:<form key>], confirm <transfer>, withdraw <transfer>, undo <transfer>
 *        ... reserve <quantity>:<position>:<building>[:<form key>], provide <quantity>:<line of a request> (what the buyer takes from the store)
 *        ... change <change of the contract> (approves it), sheet <what the customer was sent>:<answer, or "back">, ask <draft of an estimate>:<form key> (for a change, from the file)
 *        ... submit <report> (sends it), shut <project> (closes it), first <person> (the first page of the day)
 *        ... send <change of the contract>[:<form key>] (to the customer), signed <change of the contract>:<answer> (on paper, the file is photo.jpg)
 *        ... attend <project>:<master>:<share of the day, or how many of a crew>:<day>, rest <first day of a holiday>:<last day>[:<form key>]
 *        ... divide <installation in the price>:<invoice line>, met <answer to "Eyni işdir?">:<terms>:<invoice line>
 *        ... terms <project>:<phone of somebody new>[:<form key>], hire <card of a master>, forget <card of a master>, accrue <quantity>:<terms>, stage <stage>, salary <any day of the month>, wage <amount>:<account>:<terms>[:<form key>]
 *        ... paylist <amount>:<account>:<terms>,<terms>[:<form key>] (the list of payments: so much for each of these masters)
 *        ... machine <project>:<number of a machine, or "=" and its card>[:<form key>] ("Texnika gəldi"), gone <terms>:<day> ("Getdi"), time <hours>:<terms>:<report>, hand <report> (sends it)
 */

use App\Http\Controllers\UserController;
use App\Models\Approval;
use App\Models\AssistantKey;
use App\Models\Change;
use App\Models\ChangeAnswer;
use App\Models\DailyReport;
use App\Models\Deal;
use App\Models\DealStage;
use App\Models\Estimate;
use App\Models\EstimateLine;
use App\Models\Expense;
use App\Models\ImportDraft;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\MaterialRequestLine;
use App\Models\MoneyOperation;
use App\Models\MontageAnswer;
use App\Models\Offer;
use App\Models\Performer;
use App\Models\PreparationTemplate;
use App\Models\Project;
use App\Models\Receipt;
use App\Models\ReceiptLine;
use App\Models\Supplier;
use App\Models\Transfer;
use App\Models\User;
use App\Support\Approval\Approvals;
use App\Support\Change\ChangeCheck;
use App\Support\Change\Changes;
use App\Support\Control\Unfinished;
use App\Support\Estimate\EstimateChanges;
use App\Support\Estimate\Estimates;
use App\Support\Labour\Accruing;
use App\Support\Labour\Attendance;
use App\Support\Labour\DaysOff;
use App\Support\Labour\Deals;
use App\Support\Labour\Machines;
use App\Support\Labour\Mounting;
use App\Support\Labour\Performers;
use App\Support\Labour\Salary;
use App\Support\Mobilization\Preparations;
use App\Support\Money\Billing;
use App\Support\Money\Money;
use App\Support\Money\PayList;
use App\Support\Notices;
use App\Support\Projects;
use App\Support\Report\Reporting;
use App\Support\Schedule\Planning;
use App\Support\Schedule\Schedule;
use App\Support\Supply\Purchasing;
use App\Support\Supply\Reserves;
use App\Support\Supply\Transfers;
use App\Support\Supply\Warehouse;
use App\Support\Tender\Contracts;
use App\Support\Tender\Offers;
use App\Support\Tender\Tenders;
use Brick\Math\BigDecimal;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Validation\ValidationException;

require __DIR__.'/../vendor/autoload.php';
(require __DIR__.'/../bootstrap/app.php')->make(Kernel::class)->bootstrap();

[, $signals, $number, $project, $user, $action] = $argv;
[$project, $user] = [Project::findOrFail($project), User::findOrFail($user)];
auth()->setUser($user);
config(['filesystems.disks.local.root' => "{$signals}/files"]);
/** Everything is found before the signal, as on a page that is already open. */
$prepare = [
    'issue' => function (string $what) use ($project, $user): Closure {
        [$quantity, $id, $key] = [...explode(':', $what), (string) Str::uuid()];
        $line = EstimateLine::findOrFail($id);

        return fn () => app(Warehouse::class)->move($project, $line, 'issue', ['owner' => 'company', 'quantity' => $quantity, 'happened_on' => '2026-12-23', 'given_by' => 'a', 'taken_by' => 'b', 'form_key' => $key], $user);
    },
    'return' => function (string $what) use ($project, $user): Closure {
        [$quantity, $id] = explode(':', $what);
        $item = ReceiptLine::with(ReceiptLine::ITEM)->findOrFail($id)->item();

        return fn () => app(Warehouse::class)->move($project, $item, 'supplier_return', ['owner' => 'company', 'quantity' => $quantity, 'happened_on' => '2026-12-23', 'given_by' => 'a', 'reason' => 'x', 'receipt_line_id' => (int) $id, 'form_key' => (string) Str::uuid()], $user);
    },
    'give' => function (string $what) use ($project, $user): Closure {
        [$quantity, $from, $to, $key] = [...explode(':', $what), (string) Str::uuid()];
        [$item, $target] = [EstimateLine::with('site')->findOrFail($from), EstimateLine::with('site')->findOrFail($to)];

        return fn () => app(Transfers::class)->ask($project, $item, $target, $user, ['owner' => 'company', 'quantity' => $quantity, 'happened_on' => '2026-12-23', 'reason' => 'x', 'form_key' => $key], null);
    },
    ...array_map(fn (Closure $press) => function (string $what) use ($press): Closure {
        $transfer = Transfer::with('project')->findOrFail($what);

        return fn () => $press($transfer);
    }, [
        'confirm' => fn (Transfer $transfer) => app(Transfers::class)->confirm($transfer, null, $user),
        'withdraw' => fn (Transfer $transfer) => app(Transfers::class)->withdraw($transfer),
        'undo' => fn (Transfer $transfer) => app(Transfers::class)->cancel($transfer, 'Səhv', $user),
    ]),
    'reserve' => function (string $what) use ($project): Closure {
        [$quantity, $id, $site, $key] = [...explode(':', $what), (string) Str::uuid()];
        $line = EstimateLine::findOrFail($id);

        return fn () => app(Reserves::class)->setAside($project, $line, ['company' => [(int) $site => BigDecimal::of($quantity)]], null, $key, fn () => null);
    },
    'provide' => function (string $what): Closure {
        [$quantity, $id] = explode(':', $what);
        $line = MaterialRequestLine::with(['request.project', ...MaterialRequestLine::ITEM])->findOrFail($id);

        return fn () => app(Purchasing::class)->decide($line, BigDecimal::of($quantity));
    },
    'attach' => function (string $what) use ($signals, $user): Closure {
        $receipt = Receipt::findOrFail($what);

        return fn () => app(Warehouse::class)->attach($receipt, new UploadedFile("{$signals}/photo.jpg", 'photo.jpg', test: true), $user);
    },
    'come' => function (string $what) use ($user): Closure {
        $receipt = Receipt::with('lines.uses')->findOrFail($what);
        $shown = $receipt->lines->mapWithKeys(fn (ReceiptLine $line) => [$line->id => ['quantity' => $line->quantity, 'uses' => $line->usesMark()]])->all();

        return fn () => app(Warehouse::class)->post($receipt, $user, $shown, false);
    },
    'pour' => function (string $what): Closure {
        [$quantity, $id] = explode(':', $what);
        $line = ReceiptLine::with(['receipt', ...ReceiptLine::ITEM])->findOrFail($id);

        return fn () => app(Warehouse::class)->saveUses($line->receipt, $line, [$line->item()->site_id => BigDecimal::of($quantity)]);
    },
    'turn' => function (string $what) use ($user): Closure {
        $receipt = Receipt::findOrFail($what);

        return fn () => app(Warehouse::class)->cancelReceipt($receipt, 'Səhv', $user);
    },
    // The tick is put where it is missing and taken away where it stands.
    'staff' => function (string $what) use ($user): Closure {
        [$id, $tick] = explode(':', $what);
        $person = User::findOrFail($id);
        $had = [...$person->roles()->pluck('role'), 'is_active'];
        $has = in_array($tick, $had, true) ? array_diff($had, [$tick]) : [...$had, $tick];
        $card = Request::create('/', 'PUT', ['full_name' => $person->full_name, 'username' => $person->username, 'roles' => array_values(array_diff($has, ['is_active'])), 'is_active' => in_array('is_active', $has, true), 'had_ticks' => implode(',', $had)]);
        $card->setUserResolver(fn () => $user);

        return fn () => app(UserController::class)->update($card, $person);
    },
    'person' => function (string $what) use ($user): Closure {
        // The answer is a page with the password.
        auth()->setUser($user);
        view()->share('errors', new ViewErrorBag);
        $card = Request::create('/', 'POST', ['full_name' => 'x', 'username' => $what, 'roles' => ['foreman']]);
        $card->setUserResolver(fn () => $user);

        return fn () => app(UserController::class)->store($card);
    },
    'list' => fn (string $what) => fn () => app(Preparations::class)->saveTemplate(new PreparationTemplate, $what, ['site' => ["Hasar {$user->id}"]]),
    'approve' => function (string $what) use ($user): Closure {
        $report = DailyReport::findOrFail($what);

        return fn () => app(Reporting::class)->approve($report, $user);
    },
    'submit' => function (string $what): Closure {
        $report = DailyReport::findOrFail($what);

        return fn () => app(Reporting::class)->send($report);
    },
    'shut' => function (string $what) use ($user): Closure {
        $done = Project::findOrFail($what);
        $seen = (new Unfinished($done, $user))->mark();

        return fn () => app(Projects::class)->close($done, $user, $seen);
    },
    'first' => function (string $what): Closure {
        $person = User::findOrFail($what);

        return fn () => Notices::daily($person)['reports_on']();
    },
    'pay' => function (string $what) use ($project, $user): Closure {
        [$amount, $account, $key] = [...explode(':', $what), (string) Str::uuid()];
        [$supplier, $projects] = [Supplier::firstOrFail(), $user->visibleProjects()->get()];

        return fn () => app(Money::class)->paySupplier($supplier, $user, ['from_account_id' => (int) $account, 'amount' => $amount, 'happened_on' => date('Y-m-d'), 'document' => null, 'form_key' => $key], [], $project->id, $projects);
    },
    'refund' => function (string $what) use ($project, $user): Closure {
        [$amount, $account] = explode(':', $what);
        $supplier = Supplier::firstOrFail();

        return fn () => app(Money::class)->takeBack($supplier, $project, $user, ['to_account_id' => (int) $account, 'amount' => $amount, 'happened_on' => date('Y-m-d'), 'document' => null, 'form_key' => (string) Str::uuid()]);
    },
    'repay' => function (string $what) use ($project, $user): Closure {
        [$amount, $account] = explode(':', $what);

        return fn () => app(Money::class)->giveBack($project, $user, ['from_account_id' => (int) $account, 'amount' => $amount, 'happened_on' => date('Y-m-d'), 'reason' => 'Müqavilə azalıb', 'form_key' => (string) Str::uuid()]);
    },
    'settle' => function (string $what) use ($user): Closure {
        [$amount, $account, $id] = explode(':', $what);
        $expense = Expense::findOrFail($id);

        return fn () => app(Money::class)->payExpense($expense, $user, ['from_account_id' => (int) $account, 'amount' => $amount, 'happened_on' => date('Y-m-d'), 'document' => null, 'form_key' => (string) Str::uuid()]);
    },
    'post' => function (string $what): Closure {
        $invoice = Invoice::findOrFail($what);

        return fn () => app(Billing::class)->post($invoice, [], false);
    },
    'reverse' => function (string $what) use ($user): Closure {
        $operation = MoneyOperation::with('allocations')->findOrFail($what);

        return fn () => app(Money::class)->reverse($operation, 'Səhv', $user);
    },
    'offer' => function (string $what) use ($user): Closure {
        $tender = Project::findOrFail($what);

        return fn () => app(Offers::class)->start($tender, $user, (string) Str::uuid());
    },
    'agree' => function (string $what) use ($user): Closure {
        $offer = Offer::with('project')->findOrFail($what);

        return fn () => app(Offers::class)->approve($offer, $user, fn () => null);
    },
    'decide' => function (string $what): Closure {
        [$id, $outcome] = explode(':', $what);
        $tender = Project::findOrFail($id);
        $offer = $tender->offers()->first();

        return fn () => app(Tenders::class)->decide($tender, ['outcome' => $outcome, 'decided_on' => '2026-12-23', 'offer_id' => $outcome === 'accepted' ? $offer->id : null, 'reason' => 'x']);
    },
    'sign' => function (string $what) use ($user): Closure {
        [$id, $key] = [...explode(':', $what), (string) Str::uuid()];
        $tender = Project::findOrFail($id);

        return fn () => app(Contracts::class)->sign($tender, $user, ['number' => 'M-1', 'dated_on' => '2026-12-23', 'amount' => '2200', 'vat' => 'ƏDV-siz', 'starts_on' => '2026-12-23', 'ends_on' => '2027-06-23', 'customer_name' => 'x', 'manager_id' => $user->id, 'form_key' => $key], null);
    },
    'renew' => function (string $what) use ($user): Closure {
        $draft = ImportDraft::findOrFail($what);
        $estimate = Estimate::findOrFail($draft->estimate_id);
        Storage::put($draft->file, 'x');
        $mark = (new EstimateChanges($estimate, $draft))->mark();

        return fn () => app(Estimates::class)->renew($estimate, $draft, $user, ['dated_on' => null, 'note' => null], function (EstimateChanges $now) use ($mark): void {
            if ($now->mark() !== $mark) {
                throw ValidationException::withMessages(['project' => 'x']);
            }
        });
    },
    'ask' => function (string $what) use ($user): Closure {
        [$id, $key] = explode(':', $what);
        $draft = ImportDraft::findOrFail($id);
        $estimate = Estimate::findOrFail($draft->estimate_id);

        return fn () => app(Changes::class)->fromFile($estimate, $draft, $user, ['what' => 'x', 'asked_by' => 'letter', 'form_key' => $key], fn () => null);
    },
    'open' => fn (string $what) => fn () => app(Projects::class)->open($user, ['name' => 'x', 'customer_id' => $project->customer_id, 'status' => 'preparing', 'form_key' => $what]),
    'tender' => fn (string $what) => fn () => app(Tenders::class)->open($user, ['name' => 'x', 'customer_id' => $project->customer_id, 'responsible_id' => $user->id, 'form_key' => $what]),
    'key' => fn (string $what) => fn () => AssistantKey::issue($user, ['form_key' => $what, 'name' => 'x', 'months' => 1]),
    'plan' => function (string $what) use ($project, $user): Closure {
        [$quantity, $id] = explode(':', $what);
        $line = EstimateLine::findOrFail($id);

        return fn () => app(Planning::class)->add($project, $user, $line, [
            'title' => 'x', 'quantity' => $quantity, 'starts_on' => '2027-03-01', 'ends_on' => '2027-03-06', 'responsible_id' => $user->id, 'executor' => null, 'resource' => null, 'form_key' => (string) Str::uuid(),
        ]);
    },
    'enforce' => function (string $what) use ($user): Closure {
        $planned = Project::findOrFail($what);
        $mark = (new Schedule($planned))->mark();

        return fn () => app(Planning::class)->approve($planned, $user, 'x', (string) Str::uuid(), function (Schedule $now) use ($mark): void {
            if ($now->mark() !== $mark) {
                throw ValidationException::withMessages(['project' => 'x']);
            }
        });
    },
    'order' => function (string $what) use ($project, $user): Closure {
        [$quantity, $id] = explode(':', $what);
        $supplier = Supplier::firstOrFail();

        return function () use ($project, $user, $supplier, $quantity, $id): void {
            $order = app(Purchasing::class)->saveOrder($project, null, $user, ['supplier_id' => $supplier->id, 'form_key' => (string) Str::uuid()], [(int) $id => ['quantity' => $quantity, 'price' => '5', 'excess_reason' => 'x']], true);
            if ($order->objections) {
                throw ValidationException::withMessages($order->objections);
            }
        };
    },
    'answer' => function (string $what) use ($user): Closure {
        [$id, $answer] = explode(':', $what);
        $approval = Approval::with(['project', 'options'])->findOrFail($id);
        // The staff writes down what stands on a paper, or takes the question back.
        $paper = $user->isOutsider() ? null : ['decided_name' => 'x', 'decided_on' => today()->format('Y-m-d')];

        return fn () => $answer === 'cancelled' ? app(Approvals::class)->cancel($approval, 'x', 'sent') : app(Approvals::class)->answer($approval, $user, $answer, $approval->options->first()->id, 'x', $paper);
    },
    'change' => function (string $what) use ($user): Closure {
        $change = Change::with('project')->findOrFail($what);
        $mark = (new ChangeCheck($change))->mark();

        return fn () => app(Changes::class)->approve($change, $user, function (ChangeCheck $now) use ($mark): void {
            if ($now->mark() !== $mark) {
                throw ValidationException::withMessages(['project' => 'x']);
            }
        });
    },
    'sheet' => function (string $what) use ($user): Closure {
        [$id, $answer] = explode(':', $what);
        $sheet = ChangeAnswer::with('change.project')->findOrFail($id);

        return fn () => $answer === 'back' ? app(Changes::class)->giveBack($sheet->change, $user, 'x') : app(Changes::class)->answer($sheet, $user, $answer, 'x');
    },
    'attend' => function (string $what) use ($user): Closure {
        [$where, $performer, $answer, $day] = explode(':', $what);
        [$where, $day] = [Project::findOrFail($where), Carbon::parse($day)];
        $sheet = Attendance::sheet($where, $day);

        return fn () => app(Attendance::class)->save($where, $user, $day, ['shares' => [], 'people' => [], $sheet->rows[(int) $performer]->counts ? 'people' : 'shares' => [(int) $performer => $answer]], null, $sheet->version);
    },
    'rest' => function (string $what) use ($user): Closure {
        [$from, $to, $key] = [...explode(':', $what), (string) Str::uuid()];

        return fn () => app(DaysOff::class)->create($user, ['kind' => 'holiday', 'whose' => null, 'starts_on' => $from, 'ends_on' => $to, 'name' => null, 'form_key' => $key]);
    },
    'divide' => function (string $what) use ($user): Closure {
        [$amount, $id] = explode(':', $what);
        $seen = Mounting::version($row = InvoiceLine::with(['invoice', 'labour'])->findOrFail($id));

        return fn () => app(Mounting::class)->put($row, $user, ['amount' => $amount, 'quantity' => null, 'estimate_line_id' => $row->estimate_line_id, 'form_key' => (string) Str::uuid()], fn (InvoiceLine $now) => Mounting::version($now) === $seen || throw ValidationException::withMessages(['project' => 'x']));
    },
    'met' => function (string $what) use ($user): Closure {
        [$answer, $id, $line] = explode(':', $what);
        [$deal, $row] = [Deal::with(['project', ...Deal::NAMED])->findOrFail($id), InvoiceLine::with('invoice')->findOrFail($line)];

        return fn () => app(Mounting::class)->answer($deal, $row, $user, $answer, fn () => MontageAnswer::where('deal_id', $id)->where('invoice_line_id', $line)->doesntExist() || throw ValidationException::withMessages(['project' => 'x']));
    },
    'terms' => function (string $what) use ($user): Closure {
        [$id, $phone, $key] = [...explode(':', $what), (string) Str::uuid()];
        $where = Project::findOrFail($id);

        return fn () => app(Deals::class)->create($where, $user, ['whom' => ['name' => "x{$id} {$phone}", 'phone' => $phone], 'kind' => 'day', 'starts_on' => today()->format('Y-m-d'), 'responsible_id' => $user->id, 'form_key' => $key]);
    },
    'hire' => function (string $what) use ($project, $user): Closure {
        return fn () => app(Deals::class)->create($project, $user, ['whom' => ['performer_id' => (int) $what], 'kind' => 'day', 'starts_on' => today()->format('Y-m-d'), 'responsible_id' => $user->id, 'form_key' => (string) Str::uuid()]);
    },
    'forget' => function (string $what): Closure {
        $performer = Performer::findOrFail($what);

        return fn () => app(Performers::class)->drop($performer);
    },
    'accrue' => function (string $what) use ($user): Closure {
        [$quantity, $id] = explode(':', $what);
        $deal = Deal::with('project')->findOrFail($id);

        return fn () => app(Accruing::class)->byHand($deal, $user, ['quantity' => $quantity, 'day' => today()->format('Y-m-d'), 'form_key' => (string) Str::uuid()]);
    },
    'machine' => function (string $what) use ($user): Closure {
        [$id, $number, $key] = [...explode(':', $what), (string) Str::uuid()];
        $where = Project::findOrFail($id);
        $nothing = ['site_id' => null, 'operator' => null, 'with_fuel' => false, 'with_operator' => false, 'with_transport' => false];
        $which = $number[0] === '=' ? ['machine_id' => (int) substr($number, 1)] : ['kind' => 'x', 'number' => $number];

        return fn () => app(Machines::class)->arrive($where, $user, [...$nothing, ...$which, 'whom' => null, 'responsible_id' => $user->id, 'starts_on' => today()->format('Y-m-d'), 'came_time' => '08:00', 'form_key' => $key]);
    },
    'gone' => function (string $what): Closure {
        [$id, $day] = explode(':', $what);
        $deal = Deal::with('project')->findOrFail($id);

        return fn () => app(Machines::class)->go($deal, Carbon::parse($day), '18:00');
    },
    'time' => function (string $what): Closure {
        [$hours, $id, $report] = explode(':', $what);
        $report = DailyReport::with(['project', 'site'])->findOrFail($report);

        return fn () => app(Reporting::class)->putMachines($report, [(int) $id => BigDecimal::of($hours)]);
    },
    'hand' => function (string $what): Closure {
        $report = DailyReport::findOrFail($what);

        return fn () => app(Reporting::class)->send($report);
    },
    'stage' => function (string $what) use ($user): Closure {
        $stage = DealStage::with('deal.project')->findOrFail($what);

        return fn () => app(Accruing::class)->finishStage($stage, $user, (string) Str::uuid());
    },
    'salary' => function (string $what) use ($project, $user): Closure {
        $month = Carbon::parse($what);
        $version = Salary::version(Salary::of($project->id, $month));

        return fn () => app(Salary::class)->confirm($project, $user, $month, [], true, $version);
    },
    'wage' => function (string $what) use ($user): Closure {
        [$amount, $account, $id, $key] = [...explode(':', $what), (string) Str::uuid()];
        $deal = Deal::with(['performer', 'project'])->findOrFail($id);

        return fn () => app(Money::class)->payPerformer($deal->performer, $deal->project, $user, ['from_account_id' => (int) $account, 'amount' => $amount, 'happened_on' => date('Y-m-d'), 'document' => null, 'form_key' => $key], false);
    },
    'send' => function (string $what) use ($user): Closure {
        [$id, $key] = [...explode(':', $what), (string) Str::uuid()];
        $change = Change::with('project')->findOrFail($id);
        $mark = (new ChangeCheck($change))->mark();

        return fn () => app(Changes::class)->send($change, $user, today()->addWeek()->format('Y-m-d'), [], $key, function (ChangeCheck $now) use ($mark): void {
            if ($now->mark() !== $mark) {
                throw ValidationException::withMessages(['project' => 'x']);
            }
        });
    },
    'signed' => function (string $what) use ($signals, $user): Closure {
        [$id, $answer] = explode(':', $what);
        $change = Change::with('project')->findOrFail($id);

        return fn () => app(Changes::class)->paper($change, $user, ['answer' => $answer, 'name' => 'x', 'dated_on' => today()->format('Y-m-d'), 'comment' => 'x', 'form_key' => (string) Str::uuid()], [new UploadedFile("{$signals}/photo.jpg", 'photo.jpg', test: true)]);
    },
    'paylist' => function (string $what) use ($project, $user): Closure {
        [$amount, $account, $terms, $key] = [...explode(':', $what), (string) Str::uuid()];
        $sums = Deal::findMany(explode(',', $terms))->mapWithKeys(fn (Deal $deal) => [$deal->performer_id => BigDecimal::of($amount)->toScale(2)])->all();
        $seen = (new PayList($project))->version();

        return fn () => app(Money::class)->payList($project, $user, ['from_account_id' => (int) $account, 'happened_on' => date('Y-m-d'), 'form_key' => $key], $sums, $seen, null, null);
    },
][$action];
// Every second round has a pause between reading the balance and writing the movement:
// without a lock both people then read the same 40, or the same last code of a project. Rounds without it catch a database that is busy.
$pause = 0;
DB::listen(function (QueryExecuted $query) use (&$pause): void {
    if ($pause && str_starts_with($query->sql, 'select') && preg_match('/from "(stock_movements|money_operations|payment_allocations|invoices|offers|tenders|contracts|estimates|import_drafts|assistant_keys|schedule_tasks|schedule_versions|attachments|users|user_roles|approvals|approval_items|preparation_templates|stock_reserves|transfers|performers|deals|accruals|machines|report_labours|changes|change_lines|change_answers|attendances|days_off|report_duties|daily_reports)"|"code" from "projects"/', $query->sql)) {
        usleep($pause);
    }
});
$waitFor = function (string $file): void {
    for ($giveUp = microtime(true) + 60; ! is_file($file); usleep(200)) {
        clearstatcache();
        if (microtime(true) > $giveUp) {
            exit(1);
        }
    }
};
foreach (array_slice($argv, 6) as $round => $what) {
    $press = $prepare($what);
    $pause = $round % 2 ? 40000 : 0;
    touch("{$signals}/ready-{$round}-{$number}");
    $waitFor("{$signals}/go-{$round}");
    try {
        $press();
        echo 'passed ';
    } catch (ValidationException) {
        echo 'refused ';
    }
}
