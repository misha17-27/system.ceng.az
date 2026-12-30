<?php

namespace Tests\Feature;

use App\Models\Accrual;
use App\Models\Approval;
use App\Models\AssistantKey;
use App\Models\Attachment;
use App\Models\Contract;
use App\Models\Deal;
use App\Models\Estimate;
use App\Models\ImportDraft;
use App\Models\LogEntry;
use App\Models\MaterialRequestLine;
use App\Models\MoneyOperation;
use App\Models\Notice;
use App\Models\Offer;
use App\Models\Performer;
use App\Models\Project;
use App\Models\PurchaseOrderLine;
use App\Models\ScheduleTask;
use App\Models\ScheduleVersion;
use App\Models\StockMovement;
use App\Support\Estimate\Estimates;
use App\Support\Role;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use PDOException;
use PHPUnit\Framework\Attributes\TestWith;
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

    /**
     * @param  string|array{string, string}  $who  one for both, or each their own; the same with the action
     * @param  array<string>  $first  what the first person does, round by round
     * @param  ?array<string>  $second  the same when not given
     * @return array<array<string>> answers by person
     */
    private function together(string|array $who, string|array $action, array $first, ?array $second = null): array
    {
        DB::disconnect();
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

    public function test_a_waybill_sent_twice_at_once_is_kept_once(): void
    {
        File::put("{$this->folder}/photo.jpg", $this->picture()->getContent());
        $order = $this->ordered($this->line('1', '100'), '10');
        $receipts = array_map(fn () => (string) $this->startReceipt($order)->id, range(1, self::ROUNDS));
        $this->together('storekeeper', 'attach', $receipts);
        $this->assertSame(array_fill(0, self::ROUNDS, 1), Attachment::orderBy('attachable_id')->get()->countBy('attachable_id')->values()->all());
        $this->assertCount(self::ROUNDS, File::allFiles("{$this->folder}/files"));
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

    public function test_of_two_new_versions_saved_at_once_the_second_has_to_be_looked_at_again(): void
    {
        [$estimates, $first, $second] = [[], [], []];
        foreach (range(1, self::ROUNDS) as $round) {
            $estimates[] = $estimate = Estimate::create(['project_id' => $this->project->id, 'number' => "Y-{$round}", 'vat' => 'ƏDV-siz', 'file' => 'x.xlsx', 'user_id' => $this->people['director']->id]);
            $this->line('1', '100', more: ['estimate_id' => $estimate->id]);
            $draft = fn (string $who, string $quantity) => (string) ImportDraft::create([
                'project_id' => $this->project->id, 'estimate_id' => $estimate->id, 'user_id' => $this->people[$who]->id, 'filename' => 'x.xlsx', 'file' => "drafts/{$who}-{$round}.xlsx",
                'data' => ['info' => ['number' => '', 'dated_on' => '', 'vat' => ''], 'errors' => [], 'new_sites' => [], 'rows' => [['seq' => '1', 'site' => 'B01', 'section' => 'Dam işləri', 'name' => 'Dam örtüyü', 'spec' => '', 'kind' => 'both', 'unit' => 'm²', 'quantity' => $quantity, 'sale_price' => '22', 'purchase_price' => '12', 'labor_price' => '5', 'note' => '']]],
            ])->id;
            [$first[], $second[]] = [$draft('manager', '120'), $draft('director', '130')];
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
        $remove()->assertRedirect()->assertSessionHasErrors(['project' => 'Eyni anda başqa əməkdaş da yazırdı, ona görə heç nə saxlanılmadı. Yenidən basın.']);
        $this->assertSame([2, 1], [$step, MaterialRequestLine::count()]);
        $remove()->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(0, MaterialRequestLine::count());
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
}
