<?php

/**
 * Hands out material in a process of its own, so that two people really press the button at the same moment.
 * Usage: php hand-out.php <folder for signals> <own number> <project> <user> <quantity> <position>[:<form key>] ...
 */

use App\Models\EstimateLine;
use App\Models\Project;
use App\Models\User;
use App\Support\Warehouse;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

require __DIR__.'/../vendor/autoload.php';
(require __DIR__.'/../bootstrap/app.php')->make(Kernel::class)->bootstrap();

[, $signals, $number, $project, $user, $quantity] = $argv;
[$project, $user, $warehouse] = [Project::findOrFail($project), User::findOrFail($user), app(Warehouse::class)];
// Every second round has a pause between reading the balance and writing the movement:
// without a lock both people then read the same 40. Rounds without it catch a database that is busy.
$pause = 0;
DB::listen(function (QueryExecuted $query) use (&$pause): void {
    if ($pause && str_starts_with($query->sql, 'select') && str_contains($query->sql, 'from "stock_movements"')) {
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
foreach (array_slice($argv, 6) as $round => $position) {
    [$id, $key] = [...explode(':', $position), (string) Str::uuid()];
    $line = EstimateLine::findOrFail($id);
    $pause = $round % 2 ? 40000 : 0;
    touch("{$signals}/ready-{$round}-{$number}");
    $waitFor("{$signals}/go-{$round}");
    try {
        $warehouse->move($project, $line, 'issue', ['owner' => 'company', 'quantity' => $quantity, 'happened_on' => '2026-12-23', 'given_by' => 'a', 'taken_by' => 'b', 'form_key' => $key], $user);
        echo 'passed ';
    } catch (ValidationException) {
        echo 'refused ';
    }
}
