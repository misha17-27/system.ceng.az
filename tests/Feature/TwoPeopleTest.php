<?php

namespace Tests\Feature;

use App\Models\StockMovement;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\BuildsProject;
use Tests\TestCase;

/** Two people at once. Needs a database that other processes see, so nothing is wrapped in a transaction here. */
class TwoPeopleTest extends TestCase
{
    use BuildsProject;

    private const ROUNDS = 6;

    private string $folder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->folder = str_replace('\\', '/', sys_get_temp_dir()).'/two-people-'.uniqid();
        File::makeDirectory($this->folder);
        if (DB::getDriverName() === 'sqlite') {
            touch("{$this->folder}/test.sqlite");
            config(['database.connections.sqlite.database' => "{$this->folder}/test.sqlite"]);
            DB::purge();
        }
        Artisan::call('migrate:fresh');
        $this->buildProject();
    }

    protected function tearDown(): void
    {
        // Leaves nothing behind for the tests that run after this one.
        Artisan::call('migrate:fresh');
        RefreshDatabaseState::$migrated = false;
        DB::purge();
        File::deleteDirectory($this->folder);
        parent::tearDown();
    }

    /** @param array<string> $positions what both hand out, round by round @return array<array<string>> answers by person */
    private function handOutTogether(string $quantity, array $positions): array
    {
        DB::disconnect();
        $people = [];
        foreach ([1, 2] as $number) {
            $command = [PHP_BINARY, base_path('tests/hand-out.php'), $this->folder, $number, $this->project->id, $this->people['storekeeper']->id, $quantity, ...$positions];
            $people[$number] = new Process(array_map(strval(...), $command), env: ['DB_DATABASE' => config('database.connections.'.config('database.default').'.database')], timeout: 90);
            $people[$number]->start();
        }
        foreach (array_keys($positions) as $round) {
            while (count(glob("{$this->folder}/ready-{$round}-*")) < 2) {
                foreach ($people as $person) {
                    $this->assertTrue($person->isRunning(), $person->getOutput().$person->getErrorOutput());
                }
                usleep(500);
            }
            touch("{$this->folder}/go-{$round}");
        }

        return array_map(function (Process $person) {
            $person->wait();
            $this->assertSame(0, $person->getExitCode(), $person->getOutput().$person->getErrorOutput());

            return explode(' ', trim($person->getOutput()));
        }, $people);
    }

    public function test_two_issues_of_30_from_40_only_one_passes(): void
    {
        $items = array_map(fn (int $round) => $this->line((string) $round, '100'), range(1, self::ROUNDS));
        foreach ($items as $item) {
            $this->bring($item, '40');
        }
        [1 => $first, 2 => $second] = $this->handOutTogether('30', array_map(fn ($item) => (string) $item->id, $items));
        foreach ($items as $round => $item) {
            $answers = [$first[$round], $second[$round]];
            sort($answers);
            $this->assertSame(['passed', 'refused'], $answers);
            $this->assertNumbers(['10', '30'], [$this->stock($item)->at('stock'), $this->stock($item)->at('site')]);
        }
    }

    public function test_button_pressed_twice_at_once_hands_out_once(): void
    {
        $items = array_map(fn (int $round) => $this->line((string) $round, '100'), range(1, self::ROUNDS));
        foreach ($items as $item) {
            $this->bring($item, '100');
        }
        $answers = $this->handOutTogether('30', array_map(fn ($item) => "{$item->id}:{$this->key()}", $items));
        $this->assertSame([1 => array_fill(0, self::ROUNDS, 'passed'), 2 => array_fill(0, self::ROUNDS, 'passed')], $answers);
        $this->assertSame(self::ROUNDS, StockMovement::where('kind', 'issue')->count());
        $this->assertNumbers(['70'], [$this->stock($items[0])->at('stock')]);
    }
}
