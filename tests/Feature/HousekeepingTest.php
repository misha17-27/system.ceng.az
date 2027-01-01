<?php

namespace Tests\Feature;

use App\Models\DrawingTable;
use App\Models\Estimate;
use App\Models\ImportDraft;
use App\Models\ScheduleTable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\BuildsProject;
use Tests\MakesWorkbook;
use Tests\TestCase;

/** Copies of the database, files that have lost their record, and what nobody needs any more. */
class HousekeepingTest extends TestCase
{
    use BuildsProject, MakesWorkbook, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildProject();
    }

    /** Otherwise the browser would fetch six files again with every page, and PHP's own server answers one request at a time. */
    public function test_the_browser_keeps_ready_files_and_asks_for_changed_ones(): void
    {
        $this->assertStringContainsString('..\server.php', file_get_contents(base_path('start.bat')));
        $free = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($free, false);
        fclose($free);
        $server = Process::path(public_path())->start([PHP_BINARY, '-S', $address, '../server.php']);
        try {
            for ($tries = 0; $tries < 200 && ! ($open = @stream_socket_client("tcp://{$address}")); $tries++) {
                usleep(50000);
            }
            fclose($open);
            $answer = function (string $url) use ($address): array {
                $text = file_get_contents("http://{$address}{$url}", context: stream_context_create(['http' => ['ignore_errors' => true]]));
                $said = collect($http_response_header)->mapWithKeys(fn (string $line) => [strtolower(strtok($line, ':')) => trim(strtok(''))]);

                return [substr($http_response_header[0], 9, 3), $said->get('content-type'), $said->get('cache-control'), $text];
            };
            foreach (['css/app.css' => 'text/css; charset=UTF-8', 'js/ses.js' => 'text/javascript; charset=UTF-8', 'img/logo.png' => 'image/png', 'fonts/montserrat-Bold.woff' => 'font/woff'] as $file => $type) {
                $this->assertSame(['200', $type, 'max-age=2592000', file_get_contents(public_path($file))], $answer("/{$file}?v=1"), $file);
            }
            [$status, , $kept, $text] = $answer('/robots.txt');
            $this->assertSame(['200', null, file_get_contents(public_path('robots.txt'))], [$status, $kept, $text]);
            foreach (['/css/../../.env', '/css/%2e%2e/%2e%2e/.env', '/css/..%2f..%2f.env', '/css/..%5c..%5c.env', '/../server.php'] as $url) {
                $this->assertSame('404', $answer($url)[0], $url);
            }
        } finally {
            $server->stop();
        }

        $this->switchTo('manager');
        foreach ([$this->get(route('home')), tap($this, fn () => auth()->logout())->get(route('login'))] as $page) {
            preg_match_all('~(?:src|href)="[^"]*/((?:css|js|img)/[^"]+)"~', $page->assertOk()->content(), $files);
            $this->assertNotEmpty($files[1]);
            foreach ($files[1] as $file) {
                $this->assertSame(strtok($file, '?').'?v='.filemtime(public_path(strtok($file, '?'))), $file);
            }
        }
    }

    /** Nothing runs here at night, so it goes when somebody does the same kind of thing. */
    public function test_what_nobody_comes_back_to_goes_in_passing(): void
    {
        $load = fn () => $this->post(route('estimates.upload', $this->project->id), ['file' => $this->workbook([['1', 'B01', 'Dam', 'Panel', '', 'Material', 'm²', 10, 22, 12, 5, '']])])->assertSessionHasNoErrors();
        $this->switchTo('director');
        $load();
        $old = ImportDraft::sole();
        $this->people['estimator']->forceFill(['can_view_costs' => true])->save();
        $this->travel(ImportDraft::KEPT - 1)->days();
        $this->switchTo('estimator');
        $load();
        $this->assertSame([2, 2], [ImportDraft::count(), count(Storage::disk('local')->allFiles('drafts'))]);
        $this->travel(2)->days();
        $load();
        $this->assertNull($old->fresh());
        $this->assertSame([ImportDraft::sole()->file], Storage::disk('local')->allFiles('drafts'));

        auth()->logout();
        DB::table('cache')->insert([['key' => 'over', 'value' => '1', 'expiration' => now()->getTimestamp() - 1], ['key' => 'valid', 'value' => '1', 'expiration' => now()->getTimestamp() + 60]]);
        $this->post(route('login'), ['username' => 'nobody', 'password' => 'wrong'])->assertSessionHasErrors('username');
        $this->assertSame(['valid'], DB::table('cache')->pluck('key')->all());
    }

    /** What was read from a table is remembered while somebody may go on filling it in, and hardly anybody comes back to an old document or a closed project. */
    public function test_a_table_that_nobody_fills_in_any_more_is_forgotten(): void
    {
        [$first, $second, $bridge, $person] = [$this->drawing('AR-1'), $this->drawing('AR-2'), $this->makeProject('Körpü'), $this->people['estimator']];
        DrawingTable::keep($first, 'old', $person, [1 => [1, [], 0, 1]]);
        ScheduleTable::keep($this->project, $person, ['old' => [1 => []]]);
        $this->travel(91)->days();
        DrawingTable::keep($second, 'new', $person, [1 => [1, [], 0, 1]]);
        ScheduleTable::keep($bridge, $person, ['new' => [1 => []]]);
        $this->assertSame([['new'], ['new']], [DrawingTable::pluck('token')->all(), ScheduleTable::pluck('token')->all()]);
    }

    public function test_files_are_compared_with_the_database(): void
    {
        $report = $this->report();
        $this->post(route('reports.photos', $report->id), ['photos' => [$this->picture('a.jpg'), $this->picture('b.jpg')]])->assertSessionHasNoErrors();
        Estimate::where('file', '!=', '')->update(['file' => 'estimates/L-001/s.xlsx']);
        $disk = Storage::disk('local');
        $disk->put('estimates/L-001/s.xlsx', 'x');
        // An estimate typed in by hand has no file.
        Estimate::create(['project_id' => $this->project->id, 'number' => 'Ə-1', 'vat' => 'ƏDV-siz', 'file' => '', 'user_id' => $this->people['estimator']->id]);
        $this->assertSame([0, "Files on the disk: 3. Missing: 0. Unknown to the database: 0.\n"], [Artisan::call('files:check'), str_replace("\r", '', Artisan::output())]);
        [$gone] = $report->attachments()->orderBy('id')->get()->all();
        $disk->delete($gone->path);
        $disk->put('attachments/L-009/report/2026-01/x.jpg', 'x');
        $this->assertSame(1, Artisan::call('files:check'));
        $said = Artisan::output();
        foreach (['Files on the disk: 3. Missing: 1. Unknown to the database: 1.', "Missing: attachments {$gone->id}: {$gone->path}", 'Unknown: attachments/L-009/report/2026-01/x.jpg'] as $line) {
            $this->assertStringContainsString($line, $said);
        }
        $disk->assertExists('attachments/L-009/report/2026-01/x.jpg');
    }

    /** @param callable(string, callable(string, int=): array<string>): void $work gets the folder of the copies and a function that makes one at some moment and says what lies there then */
    private function withCopies(callable $work): void
    {
        $folder = $this->tempFile().'-base';
        File::makeDirectory("{$folder}/copies", recursive: true);
        $usual = config('database.default');
        try {
            touch($file = "{$folder}/database.sqlite");
            config(['database.connections.own' => ['driver' => 'sqlite', 'database' => $file, 'prefix' => '', 'foreign_key_constraints' => true], 'database.default' => 'own']);
            DB::statement('create table goods (name text)');
            DB::table('goods')->insert(['name' => 'Şüşə']);
            $work("{$folder}/copies", function (string $moment, int $days = 14) use ($folder) {
                $this->travelTo($moment);
                $this->assertSame(0, Artisan::call('backup', ['--days' => $days]));

                return array_map(basename(...), File::glob("{$folder}/copies/*"));
            });
        } finally {
            config(['database.default' => $usual]);
            DB::purge('own');
            DB::purge('copy');
            File::deleteDirectory($folder);
        }
    }

    public function test_the_database_is_copied_and_old_copies_go(): void
    {
        $this->withCopies(function (string $folder, callable $copy) {
            // The window was closed while a copy was being made.
            array_map(fn (string $end) => touch("{$folder}/2026-12-22_080000.sqlite.77.part{$end}"), ['', '-journal']);
            array_map($copy, ['2026-12-23 08:00', '2026-12-23 17:30', '2026-12-24 08:00', '2026-12-25 08:00']);
            // Of the 23rd the last one, and everything of the two days after it.
            $this->assertSame(['2026-12-23_173000.sqlite', '2026-12-24_080000.sqlite', '2026-12-25_080000.sqlite', '2026-12-25_091500.sqlite'], $copy('2026-12-25 09:15'));
            config(['database.connections.copy' => ['driver' => 'sqlite', 'database' => "{$folder}/2026-12-25_091500.sqlite", 'prefix' => '']]);
            $this->assertSame(['Şüşə'], DB::connection('copy')->table('goods')->pluck('name')->all());
            DB::purge('copy');
            $this->assertSame(['2026-12-24_080000.sqlite', '2026-12-25_080000.sqlite', '2026-12-25_091500.sqlite', '2027-01-10_080000.sqlite'], $copy('2027-01-10 08:00', 3));
            $this->assertStringContainsString('2027-01-10_080000.sqlite, 0 MB, in database/copies. Old copies removed: 1.', Artisan::output());
            $this->assertSame(['2026-12-25_091500.sqlite', '2027-01-10_080000.sqlite', '2027-01-11_080000.sqlite'], $copy('2027-01-11 08:00', 3));
        });
    }

    /** An unfinished copy would be the newest file, and whoever puts it in the place of the database starts with nothing. start.bat stops at the 2. */
    public function test_a_damaged_database_is_named_and_leaves_no_unfinished_copy(): void
    {
        $this->withCopies(function (string $folder, callable $copy) {
            $whole = $copy('2026-12-24 08:00');
            foreach (['Bu baza deyil. ', 'SQLite format 3'.chr(0)] as $rubbish) {
                DB::purge('own');
                File::put(dirname($folder).'/database.sqlite', str_repeat($rubbish, 600));
                $this->assertSame(2, Artisan::call('backup'));
                $this->assertStringContainsString('The file database\\database.sqlite is damaged.', Artisan::output());
                $this->assertSame($whole, array_map(basename(...), File::glob("{$folder}/*")));
            }
        });
        $this->assertStringContainsString("artisan backup\r\n  if errorlevel 2 if not errorlevel 3 (\r\n    pause\r\n    exit /b 1\r\n", str_replace(["\r\n", "\n"], ["\n", "\r\n"], File::get(base_path('start.bat'))));
    }

    public function test_what_a_person_keeps_beside_the_copies_stays(): void
    {
        $this->withCopies(function (string $folder, callable $copy) {
            $own = ['2026-12-10 before the update.sqlite', '2026-12-20_080000 - Copy.sqlite', 'copies.part1.rar', 'database.sqlite'];
            array_map(fn (string $name) => touch("{$folder}/{$name}"), $own);
            array_map($copy, ['2026-12-20 08:00', '2026-12-20 09:00', '2026-12-21 08:00', '2026-12-22 08:00']);
            $this->assertEqualsCanonicalizing([...$own, '2026-12-20_090000.sqlite', '2026-12-21_080000.sqlite', '2026-12-22_080000.sqlite', '2026-12-22_090000.sqlite'], $copy('2026-12-22 09:00'));
            $this->assertEqualsCanonicalizing([...$own, '2026-12-22_080000.sqlite', '2026-12-22_090000.sqlite', '2026-12-23_080000.sqlite'], $copy('2026-12-23 08:00', 2));
        });
    }

    public function test_a_wrong_clock_costs_no_copy(): void
    {
        $this->withCopies(function (string $folder, callable $copy) {
            // The clock ran four years ahead for three days and was put right then.
            array_map(fn (string $moment) => $copy($moment, 3), ['2030-05-01 08:00', '2030-05-02 08:00', '2030-05-03 08:00', '2026-12-20 08:00', '2026-12-20 09:00', '2026-12-21 08:00']);
            $this->assertSame(['2026-12-20_090000.sqlite', '2026-12-21_080000.sqlite', '2026-12-22_080000.sqlite', '2030-05-01_080000.sqlite', '2030-05-02_080000.sqlite', '2030-05-03_080000.sqlite'], $copy('2026-12-22 08:00', 3));
            $this->assertStringContainsString('2026-12-22_080000.sqlite, 0 MB', Artisan::output());
        });
    }

    /** Somebody closes the window or the power goes, and SQLite has kept what was done until then. */
    public function test_an_update_that_was_interrupted_can_be_started_again(): void
    {
        $update = require database_path('migrations/2026_12_24_000004_index_more_columns.php');
        $names = fn () => collect(Schema::getTableListing(schemaQualified: false))->flatMap(fn (string $table) => array_column(Schema::getIndexes($table), 'name'))->sort()->values()->all();
        $whole = $names();
        // It was all done, and only that was not written down any more.
        $update->up();
        $this->assertSame($whole, $names());
        $update->down();
        $before = $names();
        DB::statement('create index stock_movements_returns_index on sites (code)');
        try {
            $update->up();
            $this->fail('It has not broken off.');
        } catch (QueryException) {
            DB::statement('drop index stock_movements_returns_index');
        }
        $this->assertSame($before, $names());
        $update->up();
        $this->assertSame($whole, $names());
    }

    public function test_on_a_server_the_copy_is_made_by_other_means(): void
    {
        $usual = config('database.default');
        config(['database.default' => 'pgsql']);
        try {
            $this->assertSame([1, true], [Artisan::call('backup'), str_contains(Artisan::output(), 'pg_dump')]);
        } finally {
            config(['database.default' => $usual]);
        }
    }

    /** The other way round: what is done on a server is not done here, see MovingTest. */
    public function test_from_one_computer_to_another_the_file_is_simply_copied(): void
    {
        $usual = config('database.default');
        config(['database.default' => 'sqlite']);
        try {
            $this->assertSame([1, true], [Artisan::call('move', ['file' => 'database.sqlite']), str_contains(Artisan::output(), 'the file of the database is simply copied')]);
        } finally {
            config(['database.default' => $usual]);
        }
    }
}
