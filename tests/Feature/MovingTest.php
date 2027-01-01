<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\User;
use App\Support\Role;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PDO;
use RuntimeException;
use Tests\BuildsProject;
use Tests\TestCase;

/** What was written on a computer goes to a server with one command: from the file of SQLite to PostgreSQL. */
class MovingTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

    /** Numbers of rows with a gap between them, as after something was deleted. */
    private const IDS = [1, 2, 7];

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('The data goes to PostgreSQL, so this is only tried there.');
        }
    }

    /** A computer of its own, with its own file. Everything that is done in between is written there. */
    private function computer(callable $work): string
    {
        $server = config('database.default');
        config(['database.connections.computer' => ['driver' => 'sqlite', 'database' => $file = $this->tempFile(), 'prefix' => '', 'foreign_key_constraints' => true, 'synchronous' => 'off', 'journal_mode' => 'memory']]);
        DB::setDefaultConnection('computer');
        try {
            Artisan::call('migrate', ['--force' => true]);
            $work();
        } finally {
            DB::purge('computer');
            DB::setDefaultConnection($server);
        }

        return $file;
    }

    private function links(): array
    {
        return DB::table('pg_constraint')->where('contype', 'f')->orderBy('name')->get([DB::raw('conrelid::regclass::text || conname as name'), DB::raw('pg_get_constraintdef(oid) as rule')])->map(fn ($link) => (array) $link)->all();
    }

    /** What the system writes into a column of this type, and what the server has to have then. */
    private function sample(array $column, int $n): array
    {
        $type = $column['type'];
        if ($n === 1 && $column['nullable']) {
            return [null, null];
        }
        if (str_starts_with($type, 'numeric')) {
            [$all, $scale] = array_map(intval(...), explode(',', Str::between($type, '(', ')')));
            $value = ['0.1', '-7.05', str_repeat('9', min($all, 15) - $scale).'.'.str_repeat('9', $scale)][$n];

            return [$value, (string) BigDecimal::of(rtrim($value, '.'))->toScale($scale, RoundingMode::HalfUp)];
        }
        $text = "{$n} Şüşə \"N\" \\t 'ə';\t— 😀\r\n\\N, ".str_repeat('İıĞğ ', 60);

        return match ($type) {
            'boolean' => [$n === 1 ? 0 : 1, $n !== 1],
            // With the time, as the models write a day into SQLite, and without it.
            'date' => [['2026-12-31 00:00:00', '2027-02-28', '1999-01-01 00:00:00'][$n], ['2026-12-31', '2027-02-28', '1999-01-01'][$n]],
            'timestamp(0) without time zone' => ["2026-12-31 23:59:5{$n}", "2026-12-31 23:59:5{$n}"],
            // In the order of the rows, and once in capital letters: PostgreSQL gives them back small.
            'uuid' => [$uuid = $n.substr($n ? Str::uuid()->toString() : 'ABCDEF01-2345-4678-9ABC-DEF012345678', 1), strtolower($uuid)],
            'json' => array_fill(0, 2, json_encode(['ad' => $text, 'b' => [1, 2.5, null, true]], JSON_UNESCAPED_UNICODE)),
            'smallint' => array_fill(0, 2, [0, 5, 32767][$n]),
            'integer' => array_fill(0, 2, [0, -5, 2147483647][$n]),
            'bigint' => array_fill(0, 2, [0, 5, 9007199254740993][$n]),
            'text' => [$text, $text],
            default => array_fill(0, 2, mb_substr($text, 0, (int) Str::between($type, '(', ')'))),
        };
    }

    public function test_every_column_of_every_table_arrives_as_it_was(): void
    {
        $links = $this->links();
        $server = config('database.default');
        $expected = [];
        $file = $this->computer(function () use (&$expected, $server) {
            Schema::disableForeignKeyConstraints();
            foreach (array_diff(Schema::getTableListing(schemaQualified: false), ['migrations', 'sqlite_sequence']) as $table) {
                DB::table($table)->delete();
                $links = array_merge(...array_column(Schema::getForeignKeys($table), 'columns'));
                foreach (self::IDS as $n => $id) {
                    [$written, $wanted] = [[], []];
                    foreach (Schema::connection($server)->getColumns($table) as $column) {
                        $isNumber = $column['name'] === 'id' && $column['type'] === 'bigint' || in_array($column['name'], $links, true);
                        [$written[$column['name']], $wanted[$column['name']]] = $isNumber ? [$id, $id] : $this->sample($column, $n);
                    }
                    DB::table($table)->insert($written);
                    $expected[$table][] = $wanted;
                }
            }
            // The sums that SQLite itself has made, and a row that is not there any more.
            DB::table('stock_movements')->where('id', 1)->update(['quantity' => DB::raw('0.1 + 0.2')]);
            $expected['stock_movements'][0]['quantity'] = '0.3000';
            DB::table('customers')->insert(['id' => 90, 'name' => 'Silinmiş', 'sector' => 'private']);
            DB::table('customers')->where('id', 90)->delete();
        });

        $this->assertSame(0, Artisan::call('move', ['file' => $file]), Artisan::output());
        $own = ['sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs'];
        $this->assertGreaterThan(75, count($expected));
        foreach ($expected as $table => $rows) {
            $arrived = DB::table($table)->when($table === 'log_entries', fn ($query) => $query->where('id', '<=', 7))->orderBy(array_key_first($rows[0]))->get()->map(fn ($row) => (array) $row)->all();
            $this->assertSame(in_array($table, $own, true) ? [] : $rows, $arrived, $table);
        }
        $this->assertSame($links, $this->links());
        $this->assertSame('Məlumat kompüterdən serverə köçürüldü', DB::table('log_entries')->orderByDesc('id')->value('text'));
        // The number of the deleted one is not given again, and the other tables go on after their last row.
        $this->assertSame([91, 8], [Customer::create(['name' => 'Yeni', 'sector' => 'private'])->id, DB::table('suppliers')->insertGetId(['name' => 'Yeni MMC'])]);
    }

    public function test_the_pages_say_the_same_as_on_the_computer(): void
    {
        $this->travelTo('2026-12-23 10:00');
        $pages = function (): array {
            $this->people = User::with('roles')->get()->keyBy('username')->all();
            $seen = [];
            $open = [
                'director' => ['panel', 'projects.show', 'projects.result', 'summary', 'stock', 'invoices', 'cash', 'users', 'estimates.show', 'notices', 'journal'],
                'manager' => ['projects.show', 'reports', 'reports.show', 'control', 'check', 'schedule'], 'storekeeper' => ['stock', 'receipts.show'],
                'buyer' => ['purchases', 'orders.show', 'suppliers.show'], 'foreman' => ['tasks', 'requests'], 'customer' => ['cabinet.show'],
            ];
            foreach ($open as $who => $names) {
                foreach ($names as $name) {
                    $seen["{$who} {$name}"] = self::withoutMarks($this->switchTo($who)->get(route($name, 1))->assertOk()->getContent());
                }
            }

            return $seen;
        };
        $before = [];
        $file = $this->computer(function () use (&$before, $pages) {
            $this->buildProject();
            $line = $this->line('5', '400');
            $this->bring($line, '120.55', '7.25');
            $this->ordered($line, '50', '6.9999');
            $this->approve($this->reported([[$line, '33.3333']], [[$line, '30.1']]));
            $account = $this->account();
            $this->invoice([[$line, '120.55', '7.25']]);
            $this->pay($account, '100.10');
            $this->spend('45.67');
            $this->task();
            $before = $pages();
        });
        $this->assertSame([0, true], [Artisan::call('move', ['file' => $file]), str_contains($said = Artisan::output(), 'Every row was read again')], $said);
        DB::table('log_entries')->where('text', 'Məlumat kompüterdən serverə köçürüldü')->delete();
        $this->assertSame($before, $pages());
        // Everybody signs in with the password they have.
        $this->flushSession();
        auth()->logout();
        $this->post(route('login'), ['username' => 'manager', 'password' => 'Korpu-tikinti-77'])->assertRedirect();
        $this->assertSame('manager', auth()->user()?->username);
    }

    private function assertNothingBrought(string $words, string $file): void
    {
        $state = fn (): array => [User::count(), DB::table('customers')->count(), DB::table('expense_categories')->orderBy('id')->pluck('name')->all(), $this->links()];
        $before = $state();
        $this->assertSame(1, Artisan::call('move', ['file' => $file]));
        $this->assertStringContainsString($words, Artisan::output());
        $this->assertSame($before, $state());
    }

    /** The file of a computer that was changed in some way. */
    private function changed(string $file, string $how): string
    {
        copy($file, $other = $this->tempFile());
        (new PDO("sqlite:{$other}"))->exec($how);

        return $other;
    }

    public function test_it_says_what_is_wrong_before_it_begins(): void
    {
        $file = $this->computer(fn () => $this->person('rehber', [Role::Director]));
        $this->assertNothingBrought('There is no file', "{$file}.none");
        File::put($rubbish = $this->tempFile(), str_repeat('Bu baza deyil. ', 600));
        $this->assertNothingBrought('is damaged or is not the database of this system', $rubbish);
        $this->assertNothingBrought('is damaged or is not the database of this system', $this->changed($rubbish = $this->tempFile(), 'create table goods (name text)'));
        $this->assertNothingBrought('The computer has an older version', $this->changed($file, 'delete from migrations where id = (select max(id) from migrations)'));
        $this->assertNothingBrought('The server has an older version', $this->changed($file, "insert into migrations (migration, batch) values ('2099_01_01_000001_new', 9)"));
        $this->assertNothingBrought('Nobody has an account in this file', $this->changed($file, 'delete from user_roles; delete from users'));
        $this->person('admin', [Role::Admin]);
        $this->assertNothingBrought('There are accounts on the server already', $file);
    }

    /** SQLite takes a text of any length and, if it is told so, a row that points at nothing. */
    public function test_if_one_row_does_not_fit_nothing_is_brought(): void
    {
        $file = $this->computer(fn () => $this->person('rehber', [Role::Director]));
        $long = str_repeat('a', 400);
        $this->assertNothingBrought('Table customers: SQLSTATE[22001]', $this->changed($file, "insert into customers (name, sector) values ('{$long}', 'private')"));
        $this->assertNothingBrought('user_roles', $this->changed($file, "pragma foreign_keys = off; insert into user_roles (user_id, role) values (99, 'admin')"));
        // Everything is there already when the database counts its rows. If that fails, nobody may hear that nothing was brought.
        DB::connection()->beforeExecuting(fn (string $query) => $query === 'analyze' ? throw new RuntimeException('canceling statement due to statement timeout') : null);
        $this->assertSame([0, true], [Artisan::call('move', ['file' => $file]), str_starts_with($said = Artisan::output(), 'Brought: ')], $said);
        $this->assertTrue(User::firstWhere('username', 'rehber')->isDirector());
    }
}
