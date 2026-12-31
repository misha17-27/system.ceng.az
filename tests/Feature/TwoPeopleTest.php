<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Accrual;
use App\Models\Approval;
use App\Models\AssistantKey;
use App\Models\Attachment;
use App\Models\Attendance;
use App\Models\Change;
use App\Models\ChangeAnswer;
use App\Models\ChangeLine;
use App\Models\Contract;
use App\Models\Customer;
use App\Models\DailyReport;
use App\Models\DayOff;
use App\Models\Deal;
use App\Models\Estimate;
use App\Models\EstimateLine;
use App\Models\ImportDraft;
use App\Models\InvoiceLineLabour;
use App\Models\LogEntry;
use App\Models\Machine;
use App\Models\MaterialRequestLine;
use App\Models\MoneyOperation;
use App\Models\MontageAnswer;
use App\Models\Notice;
use App\Models\Offer;
use App\Models\Performer;
use App\Models\Project;
use App\Models\PurchaseOrderLine;
use App\Models\ReceiptLine;
use App\Models\ScheduleTask;
use App\Models\ScheduleVersion;
use App\Models\StockMovement;
use App\Models\StockReserve;
use App\Models\Transfer;
use App\Models\User;
use App\Support\Control\Duties;
use App\Support\Estimate\Estimates;
use App\Support\Notices;
use App\Support\Report\Progress;
use App\Support\Role;
use App\Support\Schedule\Workdays;
use App\Support\Supply\Kept;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use PDOException;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Process\Process;
use Tests\BuildsProject;
use Tests\ChecksChanges;
use Tests\TestCase;

/** Two people at once. Needs a database that other processes see, so nothing is wrapped in a transaction here. */
class TwoPeopleTest extends TestCase
{
    use BuildsProject, ChecksChanges;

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

    /**
     * @param  string|array{string, string}  $who  one for both, or each their own; the same with the action
     * @param  array<string>  $first  what the first person does, round by round
     * @param  ?array<string>  $second  the same when not given
     * @return array<array<string>> answers by person
     */
    private function together(string|array $who, string|array $action, array $first, ?array $second = null): array
    {
        DB::disconnect();
        // The signals of the time before would let both go at once, and not together.
        File::delete(File::glob("{$this->folder}/{ready,go}-*", GLOB_BRACE));
        $people = [];
        foreach ([1 => $first, 2 => $second ?? $first] as $number => $what) {
            [$person, $does] = [is_array($who) ? $who[$number - 1] : $who, is_array($action) ? $action[$number - 1] : $action];
            $command = [PHP_BINARY, base_path('tests/at-once.php'), $this->folder, $number, $this->project->id, $this->people[$person]->id, $does, ...$what];
            $people[$number] = new Process(array_map(strval(...), $command), env: ['DB_DATABASE' => config('database.connections.'.config('database.default').'.database')], timeout: 90);
            $people[$number]->start();
        }
        foreach (array_keys($first) as $round) {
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
        [1 => $first, 2 => $second] = $this->together('storekeeper', 'issue', array_map(fn ($item) => "30:{$item->id}", $items));
        foreach ($items as $round => $item) {
            $answers = [$first[$round], $second[$round]];
            sort($answers);
            $this->assertSame(['passed', 'refused'], $answers);
            $this->assertNumbers(['10', '30'], [$this->stock($item)->at('stock'), $this->stock($item)->at('site')]);
        }
    }

    /** Of 100 bags two people want 60 each: to put them aside for a building, to take them for a request, or to hand them out. */
    #[TestWith([['manager', 'storekeeper'], ['reserve', 'issue']])]
    #[TestWith([['buyer', 'director'], ['provide', 'provide']])]
    #[TestWith([['buyer', 'storekeeper'], ['provide', 'issue']])]
    public function test_the_same_bags_are_not_promised_to_one_and_given_to_another(array $who, array $does): void
    {
        $this->line('1', '10', 'B02');
        [$site, $items, $what] = [$this->line('1', '10')->site_id, [], [1 => [], 2 => []]];
        foreach (range(1, self::ROUNDS) as $round) {
            $items[] = $item = $this->line((string) $round, '1000', 'UM');
            $this->bring($item, '100');
            foreach ($does as $person => $action) {
                $what[$person + 1][] = match ($action) {
                    'issue' => "60:{$item->id}",
                    'reserve' => "60:{$item->id}:{$site}",
                    'provide' => '60:'.$this->ask($item, '60', ['for_site_id' => $site, 'excess_reason' => 'x'])->id,
                };
            }
        }
        [1 => $first, 2 => $second] = $this->together($who, $does, $what[1], $what[2]);
        foreach ($items as $round => $item) {
            $answers = [$first[$round], $second[$round]];
            sort($answers);
            $kept = Kept::ofItem($item, $this->project->id);
            $this->assertSame(['passed', 'refused'], $answers);
            $this->assertNumbers(['60', '40'], [$kept->total()->plus($kept->stock->at('site')), $kept->free()]);
        }
    }

    /** The form with the reserve has been sent twice. */
    public function test_a_reserve_saved_twice_at_once_is_kept_once(): void
    {
        $site = $this->line('1', '10', 'B02')->site_id;
        $this->line('1', '10');
        $items = array_map(fn (int $round) => $this->line((string) $round, '1000', 'UM'), range(1, self::ROUNDS));
        foreach ($items as $item) {
            $this->bring($item, '100');
        }
        $answers = $this->together('manager', 'reserve', array_map(fn ($item) => "60:{$item->id}:{$site}:{$this->key()}", $items));
        $this->assertSame([1 => array_fill(0, self::ROUNDS, 'passed'), 2 => array_fill(0, self::ROUNDS, 'passed')], $answers);
        $this->assertSame([self::ROUNDS, self::ROUNDS], [StockReserve::count(), LogEntry::where('text', 'like', 'Rezerv dəyişdi%')->count()]);
    }

    public function test_button_pressed_twice_at_once_hands_out_once(): void
    {
        $items = array_map(fn (int $round) => $this->line((string) $round, '100'), range(1, self::ROUNDS));
        foreach ($items as $item) {
            $this->bring($item, '100');
        }
        $answers = $this->together('storekeeper', 'issue', array_map(fn ($item) => "30:{$item->id}:{$this->key()}", $items));
        $this->assertSame([1 => array_fill(0, self::ROUNDS, 'passed'), 2 => array_fill(0, self::ROUNDS, 'passed')], $answers);
        $this->assertSame(self::ROUNDS, StockMovement::where('kind', 'issue')->count());
        $this->assertNumbers(['70'], [$this->stock($items[0])->at('stock')]);
    }

    /** 40 m² lie in one building, and two others want 30 of them. */
    public function test_the_last_goods_given_to_two_buildings_at_once_go_to_one_of_them(): void
    {
        $lines = array_map(fn (int $round) => array_map(fn (string $site) => $this->line((string) $round, '100', $site), ['B01', 'B02', 'B03']), range(1, self::ROUNDS));
        foreach ($lines as [$item]) {
            $this->bring($item, '40');
        }
        $to = fn (int $building) => array_map(fn (array $places) => "30:{$places[0]->id}:{$places[$building]->id}", $lines);
        [1 => $first, 2 => $second] = $this->together(['manager', 'director'], 'give', $to(1), $to(2));
        foreach ($lines as $round => [$item, $one, $two]) {
            $this->assertEqualsCanonicalizing(['passed', 'refused'], [$first[$round], $second[$round]]);
            $this->assertNumbers(['10', $first[$round] === 'passed' ? '30' : '0', $second[$round] === 'passed' ? '30' : '0'], array_map(fn ($line) => $this->stock($line)->at('stock'), [$item, $one, $two]));
        }
        $this->assertSame(range(1, self::ROUNDS), Transfer::orderBy('number')->pluck('number')->all());
    }

    public function test_a_transfer_pressed_twice_at_once_is_written_once(): void
    {
        $lines = array_map(fn (int $round) => [$this->line((string) $round, '100'), $this->line((string) $round, '100', 'B02')], range(1, self::ROUNDS));
        foreach ($lines as [$item]) {
            $this->bring($item, '100');
        }
        $answers = $this->together('manager', 'give', array_map(fn (array $both) => "30:{$both[0]->id}:{$both[1]->id}:{$this->key()}", $lines));
        $this->assertSame([1 => array_fill(0, self::ROUNDS, 'passed'), 2 => array_fill(0, self::ROUNDS, 'passed')], $answers);
        $this->assertSame([self::ROUNDS, 2 * self::ROUNDS], [Transfer::count(), StockMovement::where('kind', 'transfer')->count()]);
        foreach ($lines as [$item, $target]) {
            $this->assertNumbers(['70', '30'], [$this->stock($item)->at('stock'), $this->stock($target)->at('stock')]);
        }
    }

    /** While one person allows it, whoever has asked for it takes it back, or somebody else allows it as well. */
    #[TestWith(['storekeeper', 'withdraw', ['passed', 'refused']])]
    #[TestWith(['director', 'confirm', ['passed', 'passed']])]
    public function test_a_transfer_is_decided_once(string $who, string $action, array $expected): void
    {
        [$item, $target] = [$this->line('1', '100'), $this->line('1', '100', 'B02')];
        $this->bring($item, '100');
        $transfers = array_map(fn () => $this->give($item, $target, '10', who: 'storekeeper'), range(1, self::ROUNDS));
        [1 => $first, 2 => $second] = $this->together(['manager', $who], ['confirm', $action], array_map(fn (Transfer $transfer) => (string) $transfer->id, $transfers));
        $moved = 0;
        foreach ($transfers as $round => $transfer) {
            $this->assertEqualsCanonicalizing($expected, [$first[$round], $second[$round]]);
            $this->assertSame($isMoved = $first[$round] === 'passed', $transfer->refresh()->status === 'confirmed');
            $this->assertSame($isMoved ? 2 : 0, StockMovement::where('transfer_id', $transfer->id)->count());
            $moved += $isMoved ? 10 : 0;
        }
        $this->assertNumbers([(string) (100 - $moved), (string) $moved], [$this->stock($item)->at('stock'), $this->stock($target)->at('stock')]);
    }

    public function test_goods_handed_out_while_they_are_called_back_do_not_do_both(): void
    {
        $lines = array_map(fn (int $round) => [$this->line((string) $round, '100'), $this->line((string) $round, '100', 'B02')], range(1, self::ROUNDS));
        $transfers = array_map(function (array $both): Transfer {
            $this->bring($both[0], '40');

            return $this->give($both[0], $both[1], '30');
        }, $lines);
        [1 => $undone, 2 => $issued] = $this->together(['manager', 'storekeeper'], ['undo', 'issue'], array_map(fn (Transfer $transfer) => (string) $transfer->id, $transfers), array_map(fn (array $both) => "10:{$both[1]->id}", $lines));
        foreach ($lines as $round => [$item, $target]) {
            $this->assertNotSame($undone[$round], $issued[$round]);
            $this->assertNumbers($undone[$round] === 'passed' ? ['40', '0', '0'] : ['10', '20', '10'], [$this->stock($item)->at('stock'), $this->stock($target)->at('stock'), $this->stock($target)->at('site')]);
        }
    }

    public function test_a_waybill_sent_twice_at_once_is_kept_once(): void
    {
        File::put("{$this->folder}/photo.jpg", $this->picture()->getContent());
        $order = $this->ordered($this->line('1', '100'), '10');
        $receipts = array_map(fn () => (string) $this->startReceipt($order)->id, range(1, self::ROUNDS));
        $this->together('storekeeper', 'attach', $receipts);
        $this->assertSame(array_fill(0, self::ROUNDS, 1), Attachment::orderBy('attachable_id')->get()->countBy('attachable_id')->values()->all());
        $this->assertCount(self::ROUNDS, File::allFiles("{$this->folder}/files"));
    }

    /** 90 are accepted, and 60 of them are used up at once. */
    public function test_a_receipt_used_up_at_once_is_posted_once_and_turned_back_once(): void
    {
        $lines = $this->pouredDrafts();
        $receipts = array_map(fn (ReceiptLine $line) => (string) $line->receipt_id, $lines);
        // The second press finds it posted already.
        $this->assertSame([1 => array_fill(0, self::ROUNDS, 'passed'), 2 => array_fill(0, self::ROUNDS, 'passed')], $this->together('storekeeper', 'come', $receipts));
        $this->assertSame(['receipt' => self::ROUNDS, 'use' => self::ROUNDS], StockMovement::orderBy('kind')->get()->countBy('kind')->all());
        foreach ($lines as $line) {
            $this->assertNumbers(['30', '60'], [$this->stock($line->item())->at('stock'), $this->stock($line->item())->used()]);
        }

        [1 => $first, 2 => $second] = $this->together(['storekeeper', 'manager'], 'turn', $receipts);
        foreach ($lines as $round => $line) {
            $this->assertEqualsCanonicalizing(['passed', 'refused'], [$first[$round], $second[$round]]);
            $this->assertNumbers(['0', '0'], [$this->stock($line->item())->at('stock'), $this->stock($line->item())->used()]);
        }
        $this->assertSame(['receipt' => 2 * self::ROUNDS, 'use' => 2 * self::ROUNDS], StockMovement::orderBy('kind')->get()->countBy('kind')->all());
    }

    /** It never lies in the store, not even for the moment between the two movements. */
    public function test_what_is_used_up_at_once_is_not_there_for_anybody_else(): void
    {
        $lines = $this->pouredDrafts();
        [1 => $posted, 2 => $issued] = $this->together('storekeeper', ['come', 'issue'], array_map(fn (ReceiptLine $line) => (string) $line->receipt_id, $lines), array_map(fn (ReceiptLine $line) => "31:{$line->estimate_line_id}", $lines));
        $this->assertSame([array_fill(0, self::ROUNDS, 'passed'), array_fill(0, self::ROUNDS, 'refused')], [$posted, $issued]);
        foreach ($lines as $line) {
            $this->assertNumbers(['30', '0'], [$this->stock($line->item())->at('stock'), $this->stock($line->item())->at('site')]);
        }
    }

    /** Whoever comes second is refused: the receipt says what its page has shown, or it is posted already. */
    public function test_uses_corrected_while_the_receipt_is_posted_are_not_lost(): void
    {
        $lines = $this->pouredDrafts();
        [1 => $posted, 2 => $corrected] = $this->together(['storekeeper', 'manager'], ['come', 'pour'], array_map(fn (ReceiptLine $line) => (string) $line->receipt_id, $lines), array_map(fn (ReceiptLine $line) => "50:{$line->id}", $lines));
        foreach ($lines as $round => $line) {
            $this->assertEqualsCanonicalizing(['passed', 'refused'], [$posted[$round], $corrected[$round]]);
            $isPosted = $posted[$round] === 'passed';
            $this->assertNumbers([$isPosted ? '60' : '50'], [$line->refresh()->usedAtOnce()]);
            $this->assertNumbers($isPosted ? ['30', '60'] : ['0', '0'], [$this->stock($line->item())->at('stock'), $this->stock($line->item())->used()]);
        }
    }

    /** @return list<ReceiptLine> 90 of a material each, 60 of them used up at once, not posted yet */
    private function pouredDrafts(): array
    {
        return array_map(function (int $round): ReceiptLine {
            $receipt = $this->startReceipt(null);
            $this->post(route('receipts.line', $receipt->id), ['movqe' => $this->line((string) $round, '100')->ref(), 'quantity' => '90', 'form_key' => $this->key()])->assertSessionHasNoErrors();
            $line = $receipt->lines()->sole();
            $this->post(route('receipts.uses', [$receipt->id, $line->id]), ['rows' => [$line->site_id => '60']])->assertSessionHasNoErrors();

            return $line->load(ReceiptLine::ITEM);
        }, range(1, self::ROUNDS));
    }

    public function test_two_reports_of_30_from_40_on_the_site_only_one_is_approved(): void
    {
        [$items, $first, $second] = [[], [], []];
        foreach (range(1, self::ROUNDS) as $round) {
            $items[] = $item = $this->line((string) $round, '100');
            $this->bring($item, '40');
            $this->move($item, 'ver', '40')->assertSessionHasNoErrors();
            $first[] = $this->reported([[$item, '60']], [[$item, '30']], daysAgo: 2 * $round);
            $second[] = $this->reported([[$item, '60']], [[$item, '30']], daysAgo: 2 * $round + 1);
        }
        $ids = fn (array $reports) => array_map(fn ($report) => (string) $report->id, $reports);
        $answers = $this->together('manager', 'approve', $ids($first), $ids($second));
        foreach ($items as $round => $item) {
            $both = [$answers[1][$round], $answers[2][$round]];
            sort($both);
            $this->assertSame(['passed', 'refused'], $both);
            $this->assertNumbers(['10', '30'], [$this->stock($item)->at('site'), $this->stock($item)->used()]);
        }
        $this->assertSame('60.0', $this->percent());
    }

    public function test_one_report_approved_by_two_at_once_counts_once(): void
    {
        $reports = [];
        $item = $this->line('1', '100');
        $this->bring($item, '100');
        $this->move($item, 'ver', '100')->assertSessionHasNoErrors();
        foreach (range(1, self::ROUNDS) as $round) {
            $reports[] = (string) $this->reported([[$item, '10']], [[$item, '10']], daysAgo: $round)->id;
        }
        $answers = $this->together('manager', 'approve', $reports);
        $this->assertSame([1 => array_fill(0, self::ROUNDS, 'passed'), 2 => array_fill(0, self::ROUNDS, 'passed')], $answers);
        $this->assertSame(self::ROUNDS, StockMovement::where('kind', 'use')->count());
        $this->assertNumbers(['60', '40'], [$this->stock($item)->used(), $this->stock($item)->at('site')]);
        $this->assertSame('60.0', $this->percent());
    }

    /**
     * Foremen who have not written about the last working day, each in this project and in another one, with what they have begun.
     *
     * @return array<int, array{User, Project, DailyReport}>
     */
    private function owing(): array
    {
        [$line, $day] = [$this->line('1', '1000'), Duties::lastWorkday()];
        $rows = array_map(function (int $round): array {
            $this->people["usta{$round}"] = $foreman = $this->person("usta{$round}", [Role::Foreman]);
            $foreman->memberProjects()->attach([$this->project->id, ($other = $this->makeProject("Körpü {$round}"))->id]);

            return [$foreman, $other];
        }, range(1, self::ROUNDS));
        Duties::sync();
        DB::table('report_duties')->update(['starts_on' => $day]);

        return array_map(function (array $row, int $round) use ($line, $day): array {
            $this->fill($report = $this->report("usta{$round}", more: ['work_date' => $day]), [[$line, '1']]);

            return [...$row, $report];
        }, $rows, range(1, self::ROUNDS));
    }

    /** One project after another is closed, and in the same moment a foreman of it sends what was missing, from another project. Nobody asks for it any more, and those who have not sent theirs are still asked. */
    public function test_a_report_sent_while_another_project_is_closed_is_not_asked_for_again(): void
    {
        $rows = $this->owing();
        foreach ($rows as [$foreman]) {
            Notices::daily($foreman)['reports_on']();
        }
        $this->assertSame(self::ROUNDS, Notice::where('type', 'report_due')->count());
        $late = $this->people['foreman'];
        Notices::daily($late)['reports_on']();
        $answers = $this->together(['foreman', 'director'], ['submit', 'shut'], array_map(fn (array $row) => $row[2]->id, $rows), array_map(fn (array $row) => $row[1]->id, $rows));
        $this->assertSame([1 => array_fill(0, self::ROUNDS, 'passed'), 2 => array_fill(0, self::ROUNDS, 'passed')], $answers);
        $this->assertSame(self::ROUNDS, DailyReport::where('status', 'sent')->count());
        $this->assertSame([$late->id], Notice::where('type', 'report_due')->pluck('notifiable_id')->all());
    }

    /** The first page of the day looks for a missing report, and on another screen the same person is just sending it. */
    public function test_a_report_sent_while_the_day_begins_is_not_asked_for(): void
    {
        $rows = $this->owing();
        $answers = $this->together('foreman', ['submit', 'first'], array_map(fn (array $row) => $row[2]->id, $rows), array_map(fn (array $row) => $row[0]->id, $rows));
        $this->assertSame([1 => array_fill(0, self::ROUNDS, 'passed'), 2 => array_fill(0, self::ROUNDS, 'passed')], $answers);
        $this->assertSame(0, Notice::where('type', 'report_due')->count());
    }

    /** Whoever saves the card of a foreman holds that person and then wants all projects, to have them counted again. Whoever sends the report holds the project, and must not want the person as well. */
    public function test_a_report_sent_while_the_card_of_its_author_is_saved_keeps_nobody_waiting(): void
    {
        $rows = $this->owing();
        foreach ($rows as [$foreman]) {
            Notices::daily($foreman)['reports_on']();
        }
        $answers = $this->together(['foreman', 'director'], ['submit', 'staff'], array_map(fn (array $row) => $row[2]->id, $rows), array_map(fn (array $row) => "{$row[0]->id}:storekeeper", $rows));
        $this->assertSame([1 => array_fill(0, self::ROUNDS, 'passed'), 2 => array_fill(0, self::ROUNDS, 'passed')], $answers);
        $this->assertSame(0, Notice::where('type', 'report_due')->count());
        foreach ($rows as [$foreman]) {
            $this->assertEqualsCanonicalizing(['foreman', 'storekeeper'], $foreman->roles()->pluck('role')->all());
        }
    }

    public function test_two_payments_of_60_from_a_cash_box_with_100_only_one_passes(): void
    {
        $boxes = array_map(fn (int $round) => $this->account("Kassa {$round}", '100', 'cash'), range(1, self::ROUNDS));
        [1 => $first, 2 => $second] = $this->together('finance', 'pay', array_map(fn ($box) => "60:{$box->id}", $boxes));
        foreach ($boxes as $round => $box) {
            $answers = [$first[$round], $second[$round]];
            sort($answers);
            $this->assertSame([['passed', 'refused'], '40.00'], [$answers, $this->balance($box)]);
        }
        $this->assertNumbers([(string) (60 * self::ROUNDS)], [$this->debt()->advance]);
    }

    public function test_a_payment_pressed_twice_at_once_is_written_once(): void
    {
        $bank = $this->account(balance: '1000');
        $answers = $this->together('finance', 'pay', array_map(fn () => "60:{$bank->id}:{$this->key()}", range(1, self::ROUNDS)));
        $this->assertSame([1 => array_fill(0, self::ROUNDS, 'passed'), 2 => array_fill(0, self::ROUNDS, 'passed')], $answers);
        $this->assertSame([self::ROUNDS, '640.00'], [MoneyOperation::count(), $this->balance($bank)]);
    }

    public function test_one_advance_written_as_given_back_by_two_at_once_comes_back_once(): void
    {
        $bank = $this->account(balance: '63');
        $this->paid($bank, '63', more: ['advance_project_id' => $this->project->id]);
        // Every round takes more than a half of what is left: 32 of 63, 16 of 31 and so on.
        [1 => $first, 2 => $second] = $this->together('finance', 'refund', array_map(fn (int $round) => 2 ** (self::ROUNDS - $round).":{$bank->id}", range(1, self::ROUNDS)));
        foreach ($first as $round => $answer) {
            $this->assertNotSame($answer, $second[$round]);
        }
        $this->assertSame([1 + self::ROUNDS, '63.00'], [MoneyOperation::count(), $this->balance($bank)]);
        $this->assertNumbers(['0', '0'], [$this->debt()->advance, $this->debt()->paid]);
    }

    /** Nobody gives back more than the customer has paid, however many do it at the same moment. */
    public function test_money_given_back_to_the_customer_by_two_at_once_is_never_too_much(): void
    {
        $bank = $this->account(balance: '1000');
        $this->income($bank, '63');
        // Every round takes more than a half of what is left: 32 of 63, 16 of 31 and so on.
        [1 => $first, 2 => $second] = $this->together('finance', 'repay', array_map(fn (int $round) => 2 ** (self::ROUNDS - $round).":{$bank->id}", range(1, self::ROUNDS)));
        foreach ($first as $round => $answer) {
            $this->assertNotSame($answer, $second[$round]);
        }
        $this->assertSame([self::ROUNDS, '1000.00'], [MoneyOperation::where('kind', 'customer_refund')->count(), $this->balance($bank)]);
    }

    /** A debt is paid in a closed project, too. But whoever closes one has seen a list of what is unpaid: if it is another one by then, he looks again. */
    public function test_a_project_closed_while_its_debt_is_paid(): void
    {
        $bank = $this->account(balance: '1000');
        [$projects, $debts, $here] = [[], [], $this->project];
        foreach (range(1, self::ROUNDS) as $round) {
            $this->project = $this->makeProject("Obyekt {$round}");
            $this->project->members()->attach(array_column($this->people, 'id'));
            $debts[] = "50:{$bank->id}:{$this->spend('50')->id}";
            $projects[] = $this->project->id;
        }
        $this->project = $here;
        [1 => $paid, 2 => $closed] = $this->together(['finance', 'director'], ['settle', 'shut'], $debts, $projects);
        $this->assertSame(array_fill(0, self::ROUNDS, 'passed'), $paid);
        foreach ($projects as $round => $id) {
            $this->assertSame($closed[$round] === 'passed' ? 'closed' : 'active', Project::find($id)->status);
        }
        $this->assertSame([self::ROUNDS, '700.00'], [MoneyOperation::count(), $this->balance($bank)]);
    }

    public function test_one_expense_paid_by_two_at_once_is_paid_once(): void
    {
        $bank = $this->account(balance: '1000');
        $expenses = array_map(fn () => $this->spend('50'), range(1, self::ROUNDS));
        [1 => $first, 2 => $second] = $this->together('finance', 'settle', array_map(fn ($expense) => "50:{$bank->id}:{$expense->id}", $expenses));
        foreach ($first as $round => $answer) {
            $this->assertNotSame($answer, $second[$round]);
        }
        $this->assertSame([self::ROUNDS, '700.00'], [MoneyOperation::count(), $this->balance($bank)]);
    }

    public function test_an_invoice_posted_and_a_payment_turned_back_by_two_at_once_count_once(): void
    {
        $line = $this->line('1', '1000');
        $invoices = array_map(fn (int $round) => $this->invoice([[$line, '1', '10']], ['number' => "N-{$round}"], post: false), range(1, self::ROUNDS));
        $this->together('finance', 'post', array_map(fn ($invoice) => (string) $invoice->id, $invoices));
        $this->assertNumbers([(string) (10 * self::ROUNDS)], [$this->debt()->debt()]);
        $this->assertSame(self::ROUNDS, LogEntry::where('text', 'like', '%təsdiqləndi%')->count());

        $payments = array_map(fn () => $this->paid($this->account('Bank '.$this->key(), '100'), '10'), $invoices);
        [1 => $first, 2 => $second] = $this->together('finance', 'reverse', array_map(fn ($payment) => (string) $payment->id, $payments));
        foreach ($first as $round => $answer) {
            $this->assertNotSame($answer, $second[$round]);
        }
        $this->assertSame(2 * self::ROUNDS, MoneyOperation::count());
        $this->assertNumbers([(string) (10 * self::ROUNDS), '0'], [$this->debt()->debt(), $this->debt()->paid]);
    }

    public function test_goods_returned_and_their_invoice_posted_at_once_leave_no_reminder(): void
    {
        [$lines, $invoices] = [[], []];
        foreach (range(1, self::ROUNDS) as $round) {
            $item = $this->line((string) $round, '100');
            $lines[] = '10:'.$this->bring($item, '10', '10')->lines()->sole()->id;
            $invoices[] = (string) $this->invoice([[$item, '10', '10']], ['number' => "N-{$round}", 'dated_on' => today()->subDays(20)->format('Y-m-d'), 'due_on' => today()->subDay()->format('Y-m-d')], post: false)->id;
        }
        // One waits for the project and the money, the other only for the money: neither waits for ever.
        $answers = $this->together(['storekeeper', 'finance'], ['return', 'post'], $lines, $invoices);
        $this->assertSame([1 => array_fill(0, self::ROUNDS, 'passed'), 2 => array_fill(0, self::ROUNDS, 'passed')], $answers);
        $this->assertNumbers(['0', (string) (100 * self::ROUNDS)], [$this->debt()->debt(), $this->debt()->invoiced]);
        $this->assertSame(0, Notice::whereIn('type', ['due', 'late'])->count());
    }

    /** @return array<string> tenders with an approved version, as many as there are rounds */
    private function offered(bool $accepted): array
    {
        return array_map(function (int $round) use ($accepted) {
            $tender = $this->tender(['name' => "Obyekt {$round}"]);
            $this->offer($tender);
            if ($accepted) {
                $this->accept($tender);
            }

            return (string) $tender->id;
        }, range(1, self::ROUNDS));
    }

    public function test_an_offer_started_and_approved_by_two_at_once_is_one_offer(): void
    {
        $tenders = array_map(fn (int $round) => (string) $this->tender(['name' => "Obyekt {$round}"], ['sale_price' => '22'])->id, range(1, self::ROUNDS));
        $both = [1 => array_fill(0, self::ROUNDS, 'passed'), 2 => array_fill(0, self::ROUNDS, 'passed')];
        $this->assertSame($both, $this->together(['estimator', 'director'], 'offer', $tenders));
        $this->assertSame([1], Offer::distinct()->pluck('version')->all());
        $this->assertSame(self::ROUNDS, Offer::count());
        Offer::query()->update(['status' => 'sent']);
        $this->assertSame($both, $this->together('director', 'agree', Offer::orderBy('id')->pluck('id')->map(strval(...))->all()));
        $this->assertSame([self::ROUNDS, self::ROUNDS], [DB::table('offer_lines')->count(), Offer::where('amount', 2200)->count()]);
        $this->assertSame(self::ROUNDS, LogEntry::where('text', 'like', '%təsdiqləndi%')->count());
    }

    public function test_a_tender_decided_by_two_at_once_has_one_outcome(): void
    {
        $tenders = $this->offered(false);
        [1 => $first, 2 => $second] = $this->together(['manager', 'director'], 'decide', array_map(fn (string $id) => "{$id}:accepted", $tenders), array_map(fn (string $id) => "{$id}:lost", $tenders));
        foreach ($tenders as $round => $id) {
            $this->assertNotSame($first[$round], $second[$round]);
            $this->assertSame($first[$round] === 'passed' ? ['accepted', 'tender'] : ['lost', 'lost'], [DB::table('tenders')->where('project_id', $id)->value('outcome'), DB::table('projects')->where('id', $id)->value('status')]);
        }
    }

    public function test_a_contract_written_by_two_at_once_is_written_once(): void
    {
        $tenders = $this->offered(true);
        [1 => $first, 2 => $second] = $this->together(['manager', 'director'], 'sign', $tenders);
        foreach ($first as $round => $answer) {
            $this->assertNotSame($answer, $second[$round]);
        }
        $this->assertSame([self::ROUNDS, self::ROUNDS, 2], [Contract::count(), DB::table('estimate_versions')->count(), (int) DB::table('estimates')->max('version')]);
    }

    #[TestWith(['open'])]
    #[TestWith(['tender'])]
    public function test_projects_and_tenders_opened_at_once_have_codes_of_their_own_and_a_second_press_opens_none(string $action): void
    {
        // In the first rounds it is one form that was sent twice, in the others each of them has one of their own.
        $keys = array_map(fn () => $this->key(), range(1, self::ROUNDS));
        $others = array_map(fn (int $round) => $round > self::ROUNDS / 2 ? $this->key() : $keys[$round - 1], range(1, self::ROUNDS));
        $passed = array_fill(0, self::ROUNDS, 'passed');
        $this->assertSame([1 => $passed, 2 => $passed], $this->together(['manager', 'director'], $action, $keys, $others));
        $codes = array_map(fn (int $number) => sprintf('L-%03d', $number), range(1, 1 + self::ROUNDS * 3 / 2));
        $this->assertSame($codes, Project::orderBy('code')->pluck('code')->all());
    }

    public function test_a_key_of_the_assistant_made_twice_at_once_is_one_key_and_nobody_gets_a_sixth(): void
    {
        $forms = array_map(fn () => $this->key(), range(1, 4));
        $this->assertSame([1 => array_fill(0, 4, 'passed'), 2 => array_fill(0, 4, 'passed')], $this->together('director', 'key', $forms));
        $this->assertSame([4, 4], [AssistantKey::count(), LogEntry::where('text', 'like', '%açar yaradıldı%')->count()]);
        // One place is left, and both want it.
        $answers = array_column($this->together('director', 'key', [$forms[0], $this->key()], [$forms[0], $this->key()]), 1);
        $this->assertEqualsCanonicalizing(['passed', 'refused'], $answers);
        $this->assertSame(5, AssistantKey::count());
    }

    /** In the last round two directors switch each other off. */
    public function test_staff_cards_saved_by_two_at_once_lose_nothing_and_leave_a_director(): void
    {
        $this->people['second'] = $this->person('second', [Role::Director]);
        $people = array_map(fn (int $round) => $this->person("foreman{$round}", [Role::Foreman]), range(1, self::ROUNDS - 1));
        $cards = fn (string $tick, string $other) => [...array_map(fn ($person) => "{$person->id}:{$tick}", $people), "{$this->people[$other]->id}:is_active"];
        [1 => $first, 2 => $second] = $this->together(['director', 'second'], 'staff', $cards('buyer', 'second'), $cards('storekeeper', 'director'));
        foreach ($people as $round => $person) {
            $this->assertSame(['passed', 'passed'], [$first[$round], $second[$round]]);
            $this->assertEqualsCanonicalizing(['foreman', 'buyer', 'storekeeper'], $person->roles()->pluck('role')->all());
        }
        $this->assertEqualsCanonicalizing(['passed', 'refused'], [end($first), end($second)]);
        $this->assertSame(1, $this->people['director']->fresh()->is_active + $this->people['second']->fresh()->is_active);
    }

    /** Both have found it free. */
    #[TestWith(['person'])]
    #[TestWith(['list'])]
    public function test_a_name_that_two_want_at_once_is_given_to_one_of_them(string $action): void
    {
        $answers = $this->together(['director', 'manager'], $action, array_map(fn (int $round) => "yeni{$round}", range(1, self::ROUNDS)));
        foreach (array_map(null, $answers[1], $answers[2]) as $both) {
            $this->assertEqualsCanonicalizing(['passed', 'refused'], $both);
        }
    }

    public function test_of_two_new_versions_saved_at_once_the_second_has_to_be_looked_at_again(): void
    {
        [$estimates, $first, $second] = [[], [], []];
        foreach (range(1, self::ROUNDS) as $round) {
            $estimates[] = $estimate = Estimate::create(['project_id' => $this->project->id, 'number' => "Y-{$round}", 'vat' => 'ƏDV-siz', 'file' => 'x.xlsx', 'user_id' => $this->people['director']->id]);
            $this->line('1', '100', more: ['estimate_id' => $estimate->id]);
            [$first[], $second[]] = [$this->draft($estimate, 'manager', '120'), $this->draft($estimate, 'director', '130')];
        }
        $answers = $this->together(['manager', 'director'], 'renew', $first, $second);
        foreach ($estimates as $round => $estimate) {
            $this->assertNotSame($answers[1][$round], $answers[2][$round]);
            $this->assertSame([2, $answers[1][$round] === 'passed' ? '120.0000' : '130.0000'], [$estimate->refresh()->version, $estimate->lines()->sole()->quantity]);
            $this->assertSame('100.0000', Estimates::linesOf($estimate->versions()->sole())->sole()->quantity);
        }
        // What was refused waits for its person with the new comparison.
        $this->assertSame(self::ROUNDS, ImportDraft::count());
    }

    /** A corrected file of an estimate with one line, which this person has loaded and is looking at. */
    private function draft(Estimate $estimate, string $who, string $quantity): string
    {
        return (string) ImportDraft::create([
            'project_id' => $this->project->id, 'estimate_id' => $estimate->id, 'user_id' => $this->people[$who]->id, 'filename' => 'x.xlsx', 'file' => "drafts/{$who}-{$estimate->id}.xlsx",
            'data' => ['info' => ['number' => '', 'dated_on' => '', 'vat' => ''], 'errors' => [], 'new_sites' => [], 'rows' => [['seq' => '1', 'site' => 'B01', 'section' => 'Dam işləri', 'name' => 'Dam örtüyü', 'spec' => '', 'kind' => 'both', 'unit' => 'm²', 'quantity' => $quantity, 'sale_price' => '22', 'purchase_price' => '12', 'labor_price' => '5', 'note' => '']]],
        ])->id;
    }

    /** PostgreSQL says it in the language of its server, and PDO puts a few English words before it. */
    private function brokenOff(string $words): PDOException
    {
        return new class("SQLSTATE[40P01]: Deadlock detected: 7 {$words}") extends PDOException
        {
            protected $code = '40P01';
        };
    }

    /** Of two actions that wait for each other the database breaks one off. Done once more with the same objects it would only look as if it had been done. */
    #[TestWith(['ERROR:  deadlock detected'])]
    #[TestWith(['ОШИБКА:  обнаружена взаимоблокировка'])]
    public function test_an_action_that_was_broken_off_is_not_said_to_be_done(string $words): void
    {
        $form = ['esas' => 'yox', 'name' => 'Lampa', 'unit' => 'ədəd', 'site_id' => $this->line('1', '100')->site_id, 'extra_reason' => 'x', 'quantity' => '2', 'needed_on' => today()->format('Y-m-d'), 'form_key' => $this->key()];
        $this->switchTo('foreman')->post(route('requests.create', $this->project->id), $form)->assertSessionHasNoErrors();
        $line = MaterialRequestLine::sole();
        $step = 0;
        DB::connection()->beforeExecuting(function (string $sql) use (&$step, $words) {
            if ($step === 1) {
                $step = 2;
                throw $this->brokenOff($words);
            }
            if ($step === 0 && str_starts_with($sql, 'delete from "material_request_lines"')) {
                $step = 1;
            }
        });
        $remove = fn () => $this->delete(route('requests.remove', [$line->request_id, $line->id]));
        $remove()->assertRedirect()->assertSessionHasErrors(['project' => Project::BUSY]);
        $this->assertSame([2, 1], [$step, MaterialRequestLine::count()]);
        $remove()->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(0, MaterialRequestLine::count());
    }

    /** "Press again" says nothing of what a colleague has written on that card before. */
    public function test_an_action_that_was_broken_off_does_not_make_an_old_page_new(): void
    {
        $customer = Customer::first();
        [$url, $save] = [route('customers.edit', $customer), route('customers.update', $customer)];
        $card = fn (string $version, array $more) => [...$customer->only(['name', 'sector']), 'version' => $version, ...$more];
        $old = $this->switchTo('director')->versionOf($url);
        $this->put($save, $card($old, ['phone' => '050 111 22 33']))->assertSessionHasNoErrors();
        $isBrokenOff = false;
        DB::connection()->beforeExecuting(function (string $sql) use (&$isBrokenOff) {
            if (! $isBrokenOff && str_starts_with($sql, 'update "customers"')) {
                $isBrokenOff = true;
                throw $this->brokenOff('ERROR:  deadlock detected');
            }
        });
        $page = $this->followingRedirects()->from($url)->put($save, $card($old, ['address' => 'Bakı']))->assertSee('Yenidən basın')->getContent();
        preg_match('/name="version" value="(\w+)"/', $page, $mark);
        $this->from($url)->put($save, $card($mark[1], ['address' => 'Bakı']))->assertSessionHasErrors('project');
        $this->assertSame(['050 111 22 33', null], [$customer->refresh()->phone, $customer->address]);
    }

    /** The reminders of a project are counted while somebody marks theirs as read, and the database breaks one of the two off. To mark them once more does no harm. */
    #[TestWith(['ERROR:  deadlock detected'])]
    #[TestWith(['ОШИБКА:  обнаружена взаимоблокировка'])]
    public function test_marking_everything_as_read_is_tried_again(string $words): void
    {
        $this->task();
        $isBrokenOff = false;
        DB::connection()->beforeExecuting(function (string $sql) use (&$isBrokenOff, $words) {
            if (! $isBrokenOff && str_starts_with($sql, 'update "notifications" set "read_at"')) {
                $isBrokenOff = true;
                throw $this->brokenOff($words);
            }
        });
        $this->switchTo('foreman')->post(route('notices.read'))->assertRedirect(route('notices'))->assertSessionHasNoErrors();
        $this->assertSame([true, 0], [$isBrokenOff, Notice::whereNull('read_at')->count()]);
    }

    /** Of 100 m² two managers want to give 60 to a work each. */
    public function test_a_line_divided_by_two_at_once_is_not_given_out_twice(): void
    {
        $lines = array_map(fn (int $round) => $this->line((string) $round, '100'), range(1, self::ROUNDS));
        [1 => $first, 2 => $second] = $this->together(['manager', 'director'], 'plan', array_map(fn ($line) => "60:{$line->id}", $lines));
        foreach ($lines as $round => $line) {
            $this->assertNotSame($first[$round], $second[$round]);
            $this->assertSame(1, ScheduleTask::where('estimate_line_id', $line->id)->count());
        }
    }

    public function test_a_schedule_approved_by_two_at_once_has_one_new_version(): void
    {
        $projects = array_map(function (int $round) {
            $project = $this->makeProject("Obyekt {$round}");
            $project->members()->attach([$this->people['manager']->id, $this->people['foreman']->id]);
            $this->planned($this->line('1', '100', project: $project), '100', '2027-03-01', '2027-03-06');

            return (string) $project->id;
        }, range(1, self::ROUNDS));
        [1 => $first, 2 => $second] = $this->together(['manager', 'director'], 'enforce', $projects);
        foreach ($projects as $round => $id) {
            $this->assertNotSame($first[$round], $second[$round]);
            $this->assertSame([1, 1], [ScheduleVersion::where('project_id', $id)->count(), ScheduleTask::where('project_id', $id)->whereNotNull('quantity')->count()]);
        }
    }

    /** Two orders are placed by one agreement at the same moment. One of them fits into what is left of it, both together do not, and what the customer has not agreed to is not bought. */
    public function test_what_was_agreed_to_is_not_ordered_twice(): void
    {
        $this->agreed($item = $this->line('1', '100'));
        $line = $this->decided($item, '100');
        // In every round there is room for one: of 100, of the 40 that are left, of the last 10 and of the last 4.
        $quantities = ['60', '30', '6', '3'];
        [1 => $first, 2 => $second] = $this->together('buyer', 'order', array_map(fn (string $quantity) => "{$quantity}:{$line->id}", $quantities));
        foreach ($first as $round => $answer) {
            $this->assertNotSame($answer, $second[$round]);
        }
        // What came too late is kept as a draft.
        foreach (['ordered', 'draft'] as $status) {
            $this->assertNumbers($quantities, PurchaseOrderLine::whereRelation('order', 'status', $status)->orderBy('id')->pluck('quantity')->map(fn (string $quantity) => decimal($quantity))->all());
        }
    }

    /** The representative agrees while the manager writes a refusal down from a paper, or takes the question back. Whoever comes first has decided it, and the other one leaves no trace. */
    public function test_a_question_decided_by_two_at_once_has_one_answer(): void
    {
        $this->represent('customer');
        $otherwise = ['refused', 'refused', 'cancelled', 'cancelled', 'cancelled', 'cancelled'];
        $questions = array_map(fn (int $round) => $this->sendToCustomer($this->askCustomer($this->line("{$round}", '100'), who: 'manager')), array_keys($otherwise));
        $say = fn (Approval $question, string $answer) => "{$question->id}:{$answer}";
        [1 => $first, 2 => $second] = $this->together(['customer', 'manager'], 'answer', array_map(fn (Approval $question) => $say($question, 'approved'), $questions), array_map($say, $questions, $otherwise));
        foreach ($questions as $round => $question) {
            $this->assertNotSame($first[$round], $second[$round]);
            $agreed = $first[$round] === 'passed';
            $this->assertSame([$agreed ? 'approved' : $otherwise[$round], $agreed], [$question->refresh()->status, (bool) $question->options()->sole()->is_chosen]);
        }
        // Written, sent and decided.
        $this->assertSame(3 * count($questions), LogEntry::where('text', 'like', 'Təsdiq sorğusu №%')->count());
    }

    /** Both directors have the page open and press the same button. The estimate, the contract and the schedule change once. */
    public function test_a_change_of_the_contract_approved_by_two_at_once_comes_into_force_once(): void
    {
        $this->travelTo('2026-12-23 10:00');
        $line = $this->line('1', '100');
        $this->signed(['amount' => '2200', 'starts_on' => '2026-12-23']);
        $task = $this->inForce($line, '100', '2027-03-01', '2027-03-11');
        // An approval asks for much more than any other action, and every other round waits a moment at each question.
        $changes = array_map(fn () => (string) $this->changeAgreed($this->changeDays($this->changeRow($this->changeAsked(), $line, '10'), 1))->id, range(1, 4));
        $answers = $this->together('director', 'change', $changes);
        $this->assertSame([1 => array_fill(0, 4, 'passed'), 2 => array_fill(0, 4, 'passed')], $answers);
        $this->assertSame([4, 5, 5], [Change::where('status', 'approved')->count(), $line->estimate->refresh()->version, ScheduleVersion::count()]);
        $contract = $this->project->refresh()->contract;
        $this->assertSame(['140.0000', '140.0000', '3080.00', '05.07.2027'], [$line->refresh()->quantity, $task->refresh()->quantity, (string) $contract->sum(), $contract->endsOn()->format('d.m.Y')]);
        $this->assertSame(4, LogEntry::where('text', 'like', 'Dəyişiklik № % təsdiqləndi.%')->count());
    }

    /** The customer agrees while the manager takes the sheet back, and two people of the customer say yes and no. What was taken back has no answer, and the first of two answers counts. */
    public function test_a_sheet_answered_and_taken_back_at_once_has_no_answer_that_came_too_late(): void
    {
        $line = $this->line('1', '100');
        $this->signed(['amount' => '2200']);
        $this->mayAgree('customer');
        $this->people['second'] = $this->person('second', [Role::Customer]);
        $this->project->members()->attach($this->people['second'], ['may_agree' => true]);
        $sent = fn () => array_map(fn () => $this->changeSent($this->changeForwarded($this->changeRow($this->changeAsked(), $line, '10'))), range(1, self::ROUNDS));
        $say = fn (array $sheets, string $answer) => array_map(fn (ChangeAnswer $sheet) => "{$sheet->id}:{$answer}", $sheets);

        $sheets = $sent();
        [1 => $first, 2 => $second] = $this->together(['customer', 'manager'], 'sheet', $say($sheets, 'yes'), $say($sheets, 'back'));
        $this->assertSame(array_fill(0, self::ROUNDS, 'passed'), $second);
        foreach ($sheets as $round => $sheet) {
            $this->assertSame([$first[$round] === 'passed' ? 'yes' : null, 'counting'], [$sheet->refresh()->answer, $sheet->change()->sole()->status]);
        }

        $sheets = $sent();
        [1 => $first, 2 => $second] = $this->together(['customer', 'second'], 'sheet', $say($sheets, 'yes'), $say($sheets, 'no'));
        foreach ($sheets as $round => $sheet) {
            $this->assertNotSame($first[$round], $second[$round]);
            $this->assertSame([$first[$round] === 'passed' ? 'yes' : 'no', 'deciding'], [$sheet->refresh()->answer, $sheet->change()->sole()->status]);
        }
    }

    /** Somebody new is written down in two projects at the same moment. The phone says that he is one person: he gets one card, and terms in both. */
    public function test_one_new_phone_in_two_projects_is_one_card(): void
    {
        $bridge = $this->makeProject('Körpü');
        $in = fn (Project $project) => array_map(fn (int $round) => "{$project->id}:050 123 45 6{$round}", range(1, self::ROUNDS));
        $passed = array_fill(0, self::ROUNDS, 'passed');
        $this->assertSame([1 => $passed, 2 => $passed], $this->together('manager', 'terms', $in($this->project), $in($bridge)));
        $this->assertSame([self::ROUNDS, 2 * self::ROUNDS], [Performer::count(), Deal::count()]);
    }

    /** Somebody throws a card away at the moment when another one writes terms with it: either there are terms now, or there is no such card any more. */
    public function test_a_card_is_not_dropped_under_new_terms(): void
    {
        $cards = array_map(fn (int $round) => $this->performer("Usta {$round}")->id, range(1, self::ROUNDS));
        [1 => $hired, 2 => $dropped] = $this->together('manager', ['hire', 'forget'], $cards);
        foreach ($cards as $round => $id) {
            $isHired = $hired[$round] === 'passed';
            $this->assertSame([$isHired ? 'refused' : 'passed', $isHired, $isHired], [$dropped[$round], Performer::whereKey($id)->exists(), Deal::where('performer_id', $id)->exists()]);
        }
    }

    public function test_terms_pressed_twice_at_once_are_written_once(): void
    {
        $passed = array_fill(0, self::ROUNDS, 'passed');
        $this->assertSame([1 => $passed, 2 => $passed], $this->together('manager', 'terms', array_map(fn (int $round) => "{$this->project->id}:050 123 45 6{$round}:{$this->key()}", range(1, self::ROUNDS))));
        $this->assertSame([self::ROUNDS, self::ROUNDS], [Performer::count(), Deal::count()]);
    }

    /** Two share a job, 100 m² of it are accepted, and each of them is given 60 at the same moment. */
    public function test_the_last_volume_is_not_accrued_twice(): void
    {
        $lines = array_map(fn (int $round) => $this->line((string) $round, '100'), range(1, self::ROUNDS));
        [$first, $second] = [[], []];
        foreach ($lines as $round => $line) {
            $first[] = '60:'.($deal = $this->deal("Usta {$round}", 'volume', '8', $line))->id;
            $second[] = '60:'.$this->deal("Köməkçi {$round}", 'volume', '7', $line, ['job' => (string) $deal->id])->id;
        }
        $this->approve($this->reported(array_map(fn ($line) => [$line, '100'], $lines)))->assertSessionHasNoErrors();
        $answers = $this->together('manager', 'accrue', $first, $second);
        foreach (array_keys($lines) as $round) {
            $this->assertNotSame($answers[1][$round], $answers[2][$round]);
        }
        $this->assertSame(self::ROUNDS, Accrual::count());
    }

    public function test_a_stage_finished_by_two_at_once_counts_once(): void
    {
        $stages = range(1, self::ROUNDS);
        $deal = $this->deal('Beton Servis', 'fixed', '600', more: ['lines' => array_map(fn (int $round) => ['name' => "Mərhələ {$round}", 'amount' => '100'], $stages)]);
        $passed = array_fill(0, self::ROUNDS, 'passed');
        $this->assertSame([1 => $passed, 2 => $passed], $this->together(['foreman', 'manager'], 'stage', $deal->stages()->pluck('id')->map(strval(...))->all()));
        $this->assertSame([self::ROUNDS, self::ROUNDS], [Accrual::count(), Accrual::distinct()->count('stage_id')]);
    }

    /** Both have the list of a month open. Everybody on it is paid for it once, and the second one is not told that something went wrong. */
    public function test_a_month_confirmed_by_two_at_once_is_paid_once(): void
    {
        $months = array_map(fn (int $round) => today()->startOfMonth()->subMonths($round)->format('Y-m-d'), range(1, self::ROUNDS));
        foreach (['Elşən', 'Vaqif'] as $name) {
            $this->deal($name, 'month', '1500', more: ['starts_on' => end($months)]);
        }
        $passed = array_fill(0, self::ROUNDS, 'passed');
        $this->assertSame([1 => $passed, 2 => $passed], $this->together(['manager', 'director'], 'salary', $months));
        $this->assertSame([2 * self::ROUNDS, '18000.00'], [Accrual::count(), (string) $this->wages()->of($this->project->id)->accrued]);
    }

    /** Two foremen open their lists in the morning, and the same man stands on both of them. A day is given to him only once. */
    public function test_one_man_is_not_marked_in_two_projects_at_once(): void
    {
        $bridge = $this->makeProject('Körpü');
        $bridge->members()->attach([$this->people['foreman']->id, $this->people['manager']->id]);
        $first = $second = $same = [];
        foreach (range(1, self::ROUNDS) as $round) {
            $deal = $this->deal("Usta {$round}", 'day', '35', more: ['starts_on' => '2026-12-01']);
            $this->deal($deal->performer, 'day', '40', more: ['starts_on' => '2026-12-01'], project: $bridge);
            // Half a day here and half a day there is possible, a whole one and a half is not.
            [$first[], $second[]] = ["{$this->project->id}:{$deal->performer_id}:1:2026-12-22", "{$bridge->id}:{$deal->performer_id}:".($round % 3 ? '1' : '0.5').':2026-12-22'];
            $same[] = "{$this->project->id}:{$deal->performer_id}:0.5:2026-12-21";
        }
        $answers = $this->together(['foreman', 'manager'], 'attend', $first, $second);
        foreach (array_keys($first) as $round) {
            $this->assertNotSame($answers[1][$round], $answers[2][$round]);
        }
        $this->assertSame([self::ROUNDS, self::ROUNDS], [Attendance::count(), Attendance::distinct()->count('performer_id')]);
        // The same day of the same project, saved by two with the same answer, is one mark, and nobody is told that something went wrong.
        $passed = array_fill(0, self::ROUNDS, 'passed');
        $this->assertSame([1 => $passed, 2 => $passed], $this->together(['foreman', 'manager'], 'attend', $same));
        $this->assertSame(2 * self::ROUNDS, Attendance::count());
    }

    /** His salary is confirmed here at the moment in which he is marked there. Either the day there comes off it, or it cannot be marked any more. */
    public function test_a_day_marked_elsewhere_while_the_month_is_confirmed_is_not_paid_twice(): void
    {
        $bridge = $this->makeProject('Körpü');
        $bridge->members()->attach([$this->people['foreman']->id, $this->people['manager']->id]);
        $months = array_map(fn (int $round) => today()->startOfMonth()->subMonths($round), range(1, self::ROUNDS));
        $deal = $this->deal('Vaqif', 'month', '1500', more: ['starts_on' => end($months)->format('Y-m-d')]);
        $this->deal($deal->performer, 'day', '40', more: ['starts_on' => end($months)->format('Y-m-d')], project: $bridge);
        $days = array_map(fn (Carbon $month) => "{$bridge->id}:{$deal->performer_id}:1:".Workdays::day(Workdays::from($month) + 3)->format('Y-m-d'), $months);
        $answers = $this->together(['manager', 'foreman'], ['salary', 'attend'], array_map(fn (Carbon $month) => $month->format('Y-m-d'), $months), $days);
        foreach (array_keys($months) as $round) {
            $this->assertNotSame($answers[1][$round], $answers[2][$round]);
        }
        $this->assertSame(self::ROUNDS, Accrual::count() + Attendance::count());
        $this->assertSame(['1500.00'], Accrual::pluck('amount')->unique()->values()->all() ?: ['1500.00']);
    }

    /** The gates of two projects open at the same moment, and both write down the same new number. It is one machine with one card, and it stands in one of the two: the other one is asked whether he means it. */
    public function test_one_new_machine_at_two_gates_has_one_card_and_stands_in_one_place(): void
    {
        $bridge = $this->makeProject('Körpü');
        $at = fn (Project $project, int $series, bool $isOnce = false) => array_map(fn (int $round) => "{$project->id}:{$series}-AB-00{$round}".($isOnce ? ":{$this->key()}" : ''), range(1, self::ROUNDS));
        $isOnce = function (array $answers): void {
            for ($round = 0; $round < self::ROUNDS; $round++) {
                $this->assertNotSame($answers[1][$round], $answers[2][$round]);
            }
        };
        $isOnce($this->together('manager', 'machine', $at($this->project, 10), $at($bridge, 10)));
        $this->assertSame([self::ROUNDS, self::ROUNDS], [Machine::count(), Deal::count()]);
        // The same button twice is one machine, and nobody is told that something went wrong.
        $passed = array_fill(0, self::ROUNDS, 'passed');
        $this->assertSame([1 => $passed, 2 => $passed], $this->together('foreman', 'machine', $at($this->project, 20, true)));
        $this->assertSame([2 * self::ROUNDS, 2 * self::ROUNDS], [Machine::count(), Deal::count()]);
        // Both choose the same one from the list.
        $cards = array_map(fn (int $round) => $this->machine('Kran', "KK-{$round}", isOwn: true)->id, range(1, self::ROUNDS));
        $isOnce($this->together('manager', 'machine', ...array_map(fn (Project $project) => array_map(fn (int $id) => "{$project->id}:={$id}", $cards), [$this->project, $bridge])));
        $this->assertSame([3 * self::ROUNDS, 3 * self::ROUNDS], [Machine::count(), Deal::count()]);
    }

    /** 14 hours in one building and 14 in the other, sent by two at the same moment, and then the same by hand: a day has 24 of them, so one of the two has to look at it again. */
    public function test_a_day_of_a_machine_does_not_get_longer_because_two_write_at_once(): void
    {
        [$first, $second, $byHand] = [[], [], []];
        $crane = $this->came('Kran', null, ['number' => 'KK-1', 'came_on' => today()->subDays(30)->format('Y-m-d')]);
        foreach (range(1, self::ROUNDS) as $round) {
            foreach (['foreman' => 'B01', 'manager' => 'B02'] as $who => $site) {
                $this->machineTime($report = $this->report($who, $site, ['work_date' => today()->subDays($round)->format('Y-m-d')]), [$crane->id => '14'])->assertSessionHasNoErrors();
                $who === 'foreman' ? $first[] = $report->id : $second[] = $report->id;
            }
            $byHand[] = '14:'.$this->came('Ekskavator', 'Elçin Quliyev', ['number' => "EX-{$round}"])->id;
        }
        foreach ([$this->together(['foreman', 'manager'], 'hand', $first, $second), $this->together(['manager', 'director'], 'accrue', $byHand)] as $answers) {
            for ($round = 0; $round < self::ROUNDS; $round++) {
                $this->assertNotSame($answers[1][$round], $answers[2][$round]);
            }
        }
        $this->assertSame([self::ROUNDS, self::ROUNDS], [DailyReport::where('status', 'sent')->count(), Accrual::count()]);
    }

    /** The foreman writes its hours of today, and at that moment somebody else writes that it has left yesterday. Both cannot be true, and the second one hears it. */
    public function test_a_machine_does_not_leave_while_its_time_is_written_down(): void
    {
        $report = $this->report();
        $stays = array_map(fn (int $round) => $this->came('Ekskavator', null, ['number' => "EX-{$round}", 'came_on' => today()->subDays(30)->format('Y-m-d')]), range(1, self::ROUNDS));
        $answers = $this->together(['foreman', 'manager'], ['time', 'gone'], array_map(fn (Deal $deal) => "6:{$deal->id}:{$report->id}", $stays), array_map(fn (Deal $deal) => "{$deal->id}:".today()->subDay()->format('Y-m-d'), $stays));
        foreach ($stays as $round => $deal) {
            $isTimed = $answers[1][$round] === 'passed';
            $this->assertSame([$isTimed ? 'refused' : 'passed', $isTimed], [$answers[2][$round], $deal->refresh()->ends_on === null]);
        }
    }

    /** Both have the same day open, and about a man, or about how many of a crew came, each of them says something else. One hears that the list has changed, and what the other one has said stands there. */
    public function test_a_day_marked_by_two_at_once_is_as_one_of_them_said(): void
    {
        [$first, $second, $masters] = [[], [], []];
        foreach (range(1, self::ROUNDS) as $round) {
            $isCrew = $round > self::ROUNDS / 2;
            $masters[] = $id = $this->deal($this->performer("Usta {$round}", $isCrew ? 'crew' : 'person'), 'day', '35', more: ['starts_on' => '2026-12-01'])->performer_id;
            [$first[], $second[]] = array_map(fn (string $answer) => "{$this->project->id}:{$id}:{$answer}:2026-12-0{$round}", $isCrew ? ['6', '4'] : ['1', '0.5']);
        }
        $answers = $this->together(['foreman', 'manager'], 'attend', $first, $second);
        foreach ($masters as $round => $id) {
            $this->assertNotSame($answers[1][$round], $answers[2][$round]);
            $isFirst = $answers[1][$round] === 'passed';
            $mark = Attendance::where('performer_id', $id)->sole();
            $this->assertSame([$this->people[$isFirst ? 'foreman' : 'manager']->id, explode(':', ($isFirst ? $first : $second)[$round])[2]], [$mark->user_id, $mark->people === null ? $mark->answer() : (string) $mark->people]);
        }
    }

    /** A day is marked at the moment in which its month is confirmed in the same project. Either the mark was there first, and whoever confirms looks at the list once more, or the day is paid for and does not change any more. */
    public function test_a_day_marked_while_its_month_is_confirmed_counts_or_is_refused(): void
    {
        $months = array_map(fn (int $round) => today()->startOfMonth()->subMonths($round), range(1, self::ROUNDS));
        $from = ['starts_on' => end($months)->format('Y-m-d')];
        [$salary, $wage] = [$this->deal('Vaqif', 'month', '1500', more: $from), $this->deal('Tural', 'day', '35', more: $from)];
        $days = array_map(function (int $round, Carbon $month) use ($salary, $wage): string {
            $this->mark($wage, $day = Workdays::day(Workdays::from($month) + 3)->format('Y-m-d'));

            return "{$this->project->id}:".($round < self::ROUNDS / 2 ? "{$salary->performer_id}:0" : "{$wage->performer_id}:0.5").":{$day}";
        }, array_keys($months), $months);
        [1 => $confirmed, 2 => $marked] = $this->together(['manager', 'foreman'], ['salary', 'attend'], array_map(fn (Carbon $month) => $month->format('Y-m-d'), $months), $days);
        foreach (array_keys($months) as $round) {
            $this->assertNotSame($confirmed[$round], $marked[$round]);
        }
        $count = count(array_keys($confirmed, 'passed'));
        $this->assertSame([2 * $count, $count, self::ROUNDS - $count], [Accrual::count(), Attendance::whereNotNull('accrual_id')->count(), Attendance::whereNull('accrual_id')->where('share', '<', 1)->count()]);
        $this->assertSame((string) (1535 * $count).'.00', (string) $this->wages()->of($this->project->id)->accrued);
    }

    public function test_a_holiday_written_by_two_at_once_stands_there_once(): void
    {
        $days = array_map(fn (int $round) => "2027-0{$round}-10:2027-0{$round}-12", range(1, self::ROUNDS));
        $answers = $this->together(['manager', 'director'], 'rest', $days);
        foreach (array_keys($days) as $round) {
            $this->assertNotSame($answers[1][$round], $answers[2][$round]);
        }
        $this->assertSame(self::ROUNDS, DayOff::count());
        // The same button twice is one holiday.
        $passed = array_fill(0, self::ROUNDS, 'passed');
        $this->assertSame([1 => $passed, 2 => $passed], $this->together('manager', 'rest', array_map(fn (string $day) => str_replace('2027', '2026', $day).":{$this->key()}", $days)));
        $this->assertSame(2 * self::ROUNDS, DayOff::count());
    }

    /** Two write how much of a price is installation, or answer whether a master is paid for the same work, and each says something else. The second one has to look at it again. */
    public function test_a_price_divided_and_a_question_about_it_answered_by_two_at_once(): void
    {
        $line = $this->line('1', '1000');
        $rows = array_map(fn (int $round) => $this->invoice([[$line, '100', '9']])->lines()->sole()->id, range(1, self::ROUNDS));
        $both = fn (array $who, string $action, string $first, string $second) => $this->together($who, $action, ...array_map(fn (string $said) => array_map(fn (int $id) => "{$said}:{$id}", $rows), [$first, $second]));
        $answers = $both(['finance', 'director'], 'divide', '300', '200');
        foreach ($rows as $round => $id) {
            $this->assertNotSame($answers[1][$round], $answers[2][$round]);
            $this->assertSame($answers[1][$round] === 'passed' ? '300.00' : '200.00', InvoiceLineLabour::where('invoice_line_id', $id)->sole()->amount);
        }
        $deal = $this->deal('Elşən', 'volume', '3', $line);
        $answers = $both(['manager', 'director'], 'met', "same:{$deal->id}", "other:{$deal->id}");
        foreach ($rows as $round => $id) {
            $this->assertNotSame($answers[1][$round], $answers[2][$round]);
            $this->assertSame($answers[1][$round] === 'passed' ? 'same' : 'other', MontageAnswer::where('invoice_line_id', $id)->sole()->answer);
        }
    }

    /** 100 are owed, and two pay 60 at the same moment. The second one would be an advance, and nobody has said that this is meant. */
    public function test_a_debt_to_a_master_is_not_paid_twice(): void
    {
        $bank = $this->account(balance: '1000');
        $deals = array_map(function (int $round) {
            $this->accrue($deal = $this->deal("Usta {$round}", 'fixed', '100'), who: 'director');

            return $deal;
        }, range(1, self::ROUNDS));
        [1 => $first, 2 => $second] = $this->together('finance', 'wage', array_map(fn (Deal $deal) => "60:{$bank->id}:{$deal->id}", $deals));
        foreach ($deals as $round => $deal) {
            $this->assertNotSame($first[$round], $second[$round]);
            $this->assertSame(['100.00', '60.00', '40.00', '0.00'], $this->owed($deal));
        }
        // The same button twice is one payment.
        $answers = $this->together('finance', 'wage', array_map(fn (Deal $deal) => "40:{$bank->id}:{$deal->id}:{$this->key()}", $deals));
        $this->assertSame([array_fill(0, self::ROUNDS, 'passed'), array_fill(0, self::ROUNDS, 'passed'), 2 * self::ROUNDS, '400.00'], [$answers[1], $answers[2], MoneyOperation::count(), $this->balance($bank)]);
    }

    /** Two directors have the same request open, or one of them presses twice: the customer gets one sheet, and one reminder of it. */
    public function test_a_sheet_sent_twice_at_once_goes_out_once(): void
    {
        $line = $this->line('1', '100');
        $this->signed(['amount' => '2200']);
        $this->mayAgree('customer');
        $this->people['second'] = $this->person('second', [Role::Director]);
        $ready = fn () => array_map(fn () => $this->changeForwarded($this->changeRow($this->changeAsked(), $line, '10')), range(1, self::ROUNDS));
        $sent = fn (array $changes) => array_map(fn (Change $change) => [$change->answers()->count(), $change->refresh()->status], $changes);

        $changes = $ready();
        [1 => $first, 2 => $second] = $this->together(['director', 'second'], 'send', array_map(fn (Change $change) => (string) $change->id, $changes));
        foreach (array_keys($changes) as $round) {
            $this->assertNotSame($first[$round], $second[$round]);
        }
        $this->assertSame(array_fill(0, self::ROUNDS, [1, 'asked']), $sent($changes));

        $changes = $ready();
        $this->assertSame([1 => array_fill(0, self::ROUNDS, 'passed'), 2 => array_fill(0, self::ROUNDS, 'passed')], $this->together('director', 'send', array_map(fn (Change $change) => "{$change->id}:{$this->key()}", $changes)));
        $this->assertSame(array_fill(0, self::ROUNDS, [1, 'asked']), $sent($changes));
    }

    /** The manager writes a refusal down from a paper while the representative agrees in the cabinet. Whoever is first is written into the sheet, and the paper is never lost. */
    public function test_a_paper_and_an_answer_in_the_cabinet_at_once(): void
    {
        File::put("{$this->folder}/photo.jpg", $this->picture()->getContent());
        $line = $this->line('1', '100');
        $this->signed(['amount' => '2200']);
        $this->mayAgree('customer');
        $sheets = array_map(fn () => $this->changeSent($this->changeForwarded($this->changeRow($this->changeAsked(), $line, '10'))), range(1, self::ROUNDS));
        [1 => $clicked, 2 => $written] = $this->together(['customer', 'manager'], ['sheet', 'signed'], array_map(fn (ChangeAnswer $sheet) => "{$sheet->id}:yes", $sheets), array_map(fn (ChangeAnswer $sheet) => "{$sheet->change_id}:no", $sheets));
        $this->assertSame(array_fill(0, self::ROUNDS, 'passed'), $written);
        foreach ($sheets as $round => $sheet) {
            $change = $sheet->change()->sole();
            $this->assertSame([$clicked[$round] === 'passed' ? ['yes', 'no'] : ['no'], 'deciding'], [$change->answers()->pluck('answer')->all(), $change->status]);
            $this->assertSame([true, 1], [$change->lastAnswer()->isOnPaper(), $change->lastAnswer()->attachments()->count()]);
        }
    }

    /** The manager approves a report about the same line. It says 5 m² more than the estimate has without the change, and that is paid for in either order. */
    public function test_a_report_approved_at_the_same_moment_as_a_change_of_its_line_is_counted_once(): void
    {
        $this->travelTo('2026-12-23 10:00');
        $lines = array_map(fn (int $round) => $this->line((string) $round, '100'), range(1, self::ROUNDS));
        $this->signed(['amount' => '13200', 'starts_on' => '2026-12-23']);
        $tasks = array_map(fn (EstimateLine $line) => $this->planned($line, '100', '2026-12-23', '2027-03-11'), $lines);
        $this->approveSchedule()->assertSessionHasNoErrors();
        $reports = array_map(fn (EstimateLine $line, int $daysAgo) => (string) $this->reported([[$line, '105']], daysAgo: $daysAgo)->id, $lines, array_keys($lines));
        $changes = array_map(fn (EstimateLine $line) => $this->changeAgreed($this->changeRow($this->changeAsked(), $line, '10')), $lines);

        [1 => $first, 2 => $second] = $this->together(['director', 'manager'], ['change', 'approve'], array_map(fn (Change $change) => (string) $change->id, $changes), $reports);
        $this->assertSame(array_fill(0, self::ROUNDS, 'passed'), $second);
        // Whoever has not seen the new report has to look again, and then nothing of the change is in force.
        $passed = count(array_keys($first, 'passed'));
        $this->assertSame([$passed, 1 + $passed], [Change::where('status', 'approved')->count(), $lines[0]->estimate->refresh()->version]);
        foreach (array_keys($first, 'refused') as $round) {
            $this->pressApprove($changes[$round])->assertSessionHasNoErrors()->assertSessionHas('success');
        }
        foreach ($lines as $round => $line) {
            $this->assertSame(['110.0000', '110.0000'], [$line->refresh()->quantity, $tasks[$round]->refresh()->quantity]);
        }
        $progress = new Progress($this->project->refresh());
        $this->assertSame([azn('13860'), azn('0'), azn('14520'), '95.5'], [azn($progress->done), azn($progress->beyond), azn($this->project->contract->sum()), $this->percent()]);
        $this->assertSame([self::ROUNDS, self::ROUNDS], [LogEntry::where('text', 'like', 'Dəyişiklik № % təsdiqləndi.%')->count(), LogEntry::where('text', 'like', 'Hesabat % təsdiqləndi')->count()]);
    }

    /** Two people have loaded the corrected file of one estimate, or one person has pressed twice. The metres are asked for once. */
    public function test_a_file_from_which_two_ask_for_a_change_at_once_makes_one_request(): void
    {
        $estimates = array_map(function (int $round) {
            $estimate = Estimate::create(['project_id' => $this->project->id, 'number' => "Y-{$round}", 'vat' => 'ƏDV-siz', 'file' => 'x.xlsx', 'user_id' => $this->people['director']->id]);
            $this->line('1', '100', more: ['estimate_id' => $estimate->id]);

            return $estimate;
        }, range(1, 2 * self::ROUNDS));
        $this->signed();
        [$for, $twice] = array_chunk($estimates, self::ROUNDS);
        $file = fn (string $who) => fn (Estimate $estimate) => $this->draft($estimate, $who, '120').":{$this->key()}";
        [1 => $first, 2 => $second] = $this->together(['manager', 'director'], 'ask', array_map($file('manager'), $for), array_map($file('director'), $for));
        foreach (array_keys($for) as $round) {
            $this->assertEqualsCanonicalizing(['passed', 'refused'], [$first[$round], $second[$round]]);
        }
        $this->assertSame([self::ROUNDS, self::ROUNDS], [Change::count(), ImportDraft::count()]);

        $answers = $this->together('manager', 'ask', array_map($file('manager'), $twice));
        $this->assertSame([1 => array_fill(0, self::ROUNDS, 'passed'), 2 => array_fill(0, self::ROUNDS, 'passed')], $answers);
        $this->assertSame([2 * self::ROUNDS, 2 * self::ROUNDS, self::ROUNDS], [Change::count(), ChangeLine::count(), ImportDraft::count()]);
        $this->assertSame(array_fill(0, 2 * self::ROUNDS, '20.0000'), ChangeLine::pluck('quantity')->all());
        $this->assertSame(range(1, 2 * self::ROUNDS), Change::orderBy('number')->pluck('number')->all());
    }

    /** Friday evening: two have the same list open, and both press. Everybody on it is paid once, and the second one is told what has changed. */
    public function test_a_list_of_payments_is_not_paid_twice(): void
    {
        $bank = $this->account(balance: '10000');
        $pairs = array_map(fn (int $round) => array_map(function (string $name) use ($round) {
            $this->accrue($deal = $this->deal("{$name} {$round}", 'fixed', '100'), who: 'director');

            return $deal;
        }, ['Rauf', 'Vaqif']), range(1, self::ROUNDS));
        $names = fn (array $pair) => "{$pair[0]->id},{$pair[1]->id}";
        // Less than half of the debt: the second list would still be no advance, and nothing else would stop it.
        [1 => $first, 2 => $second] = $this->together(['finance', 'director'], 'paylist', array_map(fn (array $pair) => "40:{$bank->id}:{$names($pair)}", $pairs));
        foreach ($pairs as $round => $pair) {
            $this->assertNotSame($first[$round], $second[$round]);
            $this->assertSame([['100.00', '40.00', '60.00', '0.00'], ['100.00', '40.00', '60.00', '0.00']], array_map($this->owed(...), $pair));
        }
        // The list of one against a single payment of the other.
        [1 => $first, 2 => $second] = $this->together(['finance', 'director'], ['paylist', 'wage'], array_map(fn (array $pair) => "40:{$bank->id}:{$names($pair)}", $pairs), array_map(fn (array $pair) => "40:{$bank->id}:{$pair[1]->id}", $pairs));
        foreach ($pairs as $round => $pair) {
            $this->assertNotSame($first[$round], $second[$round]);
            $this->assertSame([$first[$round] === 'passed' ? '20.00' : '60.00', '20.00'], [$this->owed($pair[0])[2], $this->owed($pair[1])[2]]);
        }
        // The same button twice is one list.
        $before = MoneyOperation::count();
        $passed = array_fill(0, self::ROUNDS, 'passed');
        $this->assertSame([1 => $passed, 2 => $passed], $this->together('finance', 'paylist', array_map(fn (array $pair) => "5:{$bank->id}:{$names($pair)}:{$this->key()}", $pairs)));
        $this->assertSame(2 * self::ROUNDS, MoneyOperation::count() - $before);
    }

    /** 100 in the cash box, and two lists of 60 for different people: each alone would pass. */
    public function test_two_lists_do_not_empty_the_cash_box_twice(): void
    {
        $terms = array_map(function (int $number) {
            $this->accrue($deal = $this->deal("Usta {$number}", 'fixed', '1000'), who: 'director');

            return $deal->id;
        }, range(1, 4));
        $boxes = array_map(fn (int $round) => $this->account("Kassa {$round}", '100', 'cash'), range(1, self::ROUNDS));
        $list = fn (int $one, int $other) => array_map(fn (Account $box) => "30:{$box->id}:{$terms[$one]},{$terms[$other]}", $boxes);
        $answers = $this->together(['finance', 'director'], 'paylist', $list(0, 1), $list(2, 3));
        foreach ($boxes as $round => $box) {
            $this->assertNotSame($answers[1][$round], $answers[2][$round]);
            $this->assertSame('40.00', $this->balance($box));
        }
        $this->assertSame(2 * self::ROUNDS, MoneyOperation::count());
    }
}
