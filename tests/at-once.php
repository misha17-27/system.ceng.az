<?php

/**
 * Works in a process of its own, so that two people really press the button at the same moment.
 * Usage: php at-once.php <folder for signals> <own number> <project> <user> issue <quantity>:<position>[:<form key>] ...
 *        php at-once.php <folder for signals> <own number> <project> <user> approve <report> ...
 *        ... pay <amount>:<account>[:<form key>], settle <amount>:<account>:<expense>, post <invoice>, reverse <operation>, return <quantity>:<receipt line>
 */

use App\Models\DailyReport;
use App\Models\EstimateLine;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\MoneyOperation;
use App\Models\Project;
use App\Models\ReceiptLine;
use App\Models\Supplier;
use App\Models\User;
use App\Support\Billing;
use App\Support\Money;
use App\Support\Reporting;
use App\Support\Warehouse;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

require __DIR__.'/../vendor/autoload.php';
(require __DIR__.'/../bootstrap/app.php')->make(Kernel::class)->bootstrap();

[, $signals, $number, $project, $user, $action] = $argv;
[$project, $user] = [Project::findOrFail($project), User::findOrFail($user)];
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
    'approve' => function (string $what) use ($user): Closure {
        $report = DailyReport::findOrFail($what);

        return fn () => app(Reporting::class)->approve($report, $user);
    },
    'pay' => function (string $what) use ($project, $user): Closure {
        [$amount, $account, $key] = [...explode(':', $what), (string) Str::uuid()];
        [$supplier, $projects] = [Supplier::firstOrFail(), $user->visibleProjects()->get()];

        return fn () => app(Money::class)->paySupplier($supplier, $user, ['from_account_id' => (int) $account, 'amount' => $amount, 'happened_on' => date('Y-m-d'), 'document' => null, 'form_key' => $key], [], $project->id, $projects);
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
][$action];
// Every second round has a pause between reading the balance and writing the movement:
// without a lock both people then read the same 40. Rounds without it catch a database that is busy.
$pause = 0;
DB::listen(function (QueryExecuted $query) use (&$pause): void {
    if ($pause && str_starts_with($query->sql, 'select') && preg_match('/from "(stock_movements|money_operations|payment_allocations|invoices)"/', $query->sql)) {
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
