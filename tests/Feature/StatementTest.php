<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Accrual;
use App\Models\Deal;
use App\Models\Invoice;
use App\Models\InvoiceLineLabour;
use App\Models\MoneyOperation;
use App\Models\MontageAnswer;
use App\Models\Performer;
use App\Models\Project;
use App\Models\ReceiptLine;
use App\Models\StockMovement;
use App\Support\Labour\Accruing;
use App\Support\Money\Debts;
use App\Support\Money\Wages;
use App\Support\Summary\Statement;
use Brick\Math\BigDecimal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\BuildsProject;
use Tests\TestCase;

/** What is owed on any day, with the numbers of the check of step 22: whatever happens later, a month that is over says the same. */
class StatementTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

    private Account $bank;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-20 10:00');
        $this->buildProject();
        $this->bank = $this->account();
    }

    private function supplierOwed(string $until, ?string $from = null, ?Project $project = null): object
    {
        return $this->part(Statement::ofSupplier($this->supplier->id, Project::pluck('id')->all()), $until, $from, $project);
    }

    private function masterOwed(Performer|int $who, string $until, ?string $from = null, ?Project $project = null): object
    {
        return $this->part(Statement::ofPerformer($who->id ?? $who, Project::pluck('id')->all()), $until, $from, $project);
    }

    private function part(Statement $statement, string $until, ?string $from, ?Project $project): object
    {
        $zero = Debts::sum([]);
        $found = $statement->within($from, $until)[$project->id ?? $this->project->id] ?? (object) ['opening' => $zero, 'rows' => [], 'closing' => $zero];

        return (object) ['opening' => (string) $found->opening, 'closing' => (string) $found->closing, 'rows' => array_map(fn (object $row) => "{$row->day} {$row->what} {$row->amount}", $found->rows)];
    }

    public function test_a_supplier_day_by_day(): void
    {
        $line = $this->line('1', '1000', more: ['purchase_price' => '10']);
        $receipt = $this->receive($this->ordered($line, '400', '10'), '400');
        $this->invoice([[$line, '400', '10']]);
        $this->travelTo('2026-12-02 10:00');
        $first = $this->paid($this->bank, '300');
        $this->travelTo('2026-12-05 10:00');
        $this->move($line, 'techizatciya', '50', ['receipt_line_id' => $receipt->lines()->sole()->id, 'reason' => 'Keyfiyyətsizdir'])->assertSessionHasNoErrors();
        $this->travelTo('2026-12-10 10:00');
        $this->paid($this->bank, '1500');
        $this->assertSame('1700.00', $this->supplierOwed('2026-12-10')->closing);
        $this->assertSame('1700.00', (string) $this->debt()->debt());
        $this->travelTo('2026-12-15 10:00');
        $this->reverse($first)->assertSessionHasNoErrors();
        $this->assertSame(['1700.00', '2000.00'], [$this->supplierOwed('2026-12-10')->closing, $this->supplierOwed('2026-12-15')->closing]);
        $this->assertSame('2000.00', (string) $this->debt()->debt());
        // The end of a month is the beginning of the next one.
        $this->assertSame([$this->supplierOwed('2026-11-30')->closing, '4000.00'], [$this->supplierOwed('2026-12-31', '2026-12-01')->opening, '4000.00']);
        $december = $this->supplierOwed('2026-12-31', '2026-12-01');
        $this->assertCount(4, $december->rows);
        $this->assertSame(['4000.00', '2000.00'], [$december->opening, $december->closing]);
        $this->assertStringContainsString('2026-12-05 Material qaytarılıb -500.00', implode("\n", $december->rows));
    }

    /** @return array{list<string>, string, string} what is owed in both projects, the list of everybody, and the account of the supplier */
    private function inTwoProjects(callable $other): array
    {
        $shop = $this->makeProject('Mağaza');
        $shop->members()->attach($this->people['finance']);
        $other($shop);
        $invoice = $this->invoice([[$this->line('1', '1000'), '1', '2400']]);
        $this->paid($this->bank, '1000', ["{$invoice->id}-{$this->project->id}" => '1000']);
        $page = fn (array $of) => $this->said($this->switchTo('director')->get(route('summary.statement', $of))->assertOk());

        return [[$this->supplierOwed('2026-11-20')->closing, $this->supplierOwed('2026-11-20', project: $shop)->closing], $page([]), $page(['kim' => "t{$this->supplier->id}", 'dovr' => 'butun'])];
    }

    public function test_one_supplier_in_two_projects(): void
    {
        [$closing, $list, $account] = $this->inTwoProjects(function (Project $shop) {
            $invoice = $this->invoice([[$this->line('1', '1000', project: $shop), '1', '1600']]);
            $this->paid($this->bank, '500', ["{$invoice->id}-{$shop->id}" => '500']);
        });
        $this->assertSame(['1400.00', '1100.00'], $closing);
        $this->assertStringContainsString("{$this->supplier->name} 2 500,00", $list);
        $this->assertStringContainsString('Borc, AZN 2 500,00', $account);
    }

    /** Both stand in full: the advance of one project does not pay for the other. */
    public function test_a_debt_beside_an_advance(): void
    {
        [$closing, $list, $account] = $this->inTwoProjects(fn (Project $shop) => $this->paid($this->bank, '200', more: ['advance_project_id' => $shop->id, 'confirm_advance' => '1']));
        $this->assertSame(['1400.00', '-200.00'], $closing);
        $this->assertStringContainsString("{$this->supplier->name} 1 400,00 200,00", $list);
        $this->assertStringContainsString('Borc, AZN 1 400,00 Avans, AZN 200,00', $account);
        $this->assertStringNotContainsString('1 200,00', $list.$account);
    }

    /** Both have earned something, and of one of them nobody has written how much: then no sum with it is called whole. */
    public function test_work_without_a_price(): void
    {
        $line = $this->line('1', '500', more: ['kind' => 'work', 'purchase_price' => null, 'labor_price' => '8']);
        $unpriced = $this->deal('Elşən', 'volume', null, $line);
        $priced = $this->deal('Rauf', 'volume', '5', $line, ['job' => (string) $unpriced->id]);
        $this->accepted($line, '60', [$unpriced->id => '40', $priced->id => '20']);
        $page = fn (array $of) => $this->said($this->switchTo('finance')->get(route('summary.statement', $of))->assertOk());
        $why = 'Natamam: bəzi hesablamaların qiyməti hələ yazılmayıb, onlar borca daxil deyil.';
        $his = $page(['kim' => "u{$unpriced->performer_id}", 'dovr' => 'butun']);
        $this->assertStringContainsString('Borc, AZN 0,00 natamam', $his);
        $this->assertMatchesRegularExpression('/Son qalıq .{0,40}0,00 natamam/u', $his);
        $this->assertStringContainsString($why, $his);
        $this->assertStringNotContainsStringIgnoringCase('natamam', $page(['kim' => "u{$priced->performer_id}", 'dovr' => 'butun']));
        // He stands in the list of everybody although nothing is owed to him yet, as far as anybody knows.
        $all = $page([]);
        $this->assertStringContainsString('Elşən 0,00 natamam', $all);
        $this->assertStringContainsString('Rauf 100,00', $all);
        $this->assertStringContainsString($why, $all);
        // Before the work was done nothing was missing.
        $this->assertStringNotContainsStringIgnoringCase('natamam', $page(['kim' => "u{$unpriced->performer_id}", 'bas' => '2026-10-01', 'son' => '2026-10-31']));
        $this->price($unpriced, '8', today()->format('Y-m-d'))->assertSessionHasNoErrors();
        $this->assertStringContainsString('Borc, AZN 320,00', $page(['kim' => "u{$unpriced->performer_id}", 'dovr' => 'butun']));
        $this->assertStringNotContainsStringIgnoringCase('natamam', $page([]));
    }

    public function test_a_corrected_report(): void
    {
        $line = $this->line('1', '500', more: ['kind' => 'work', 'purchase_price' => null, 'labor_price' => '8']);
        $this->travelTo('2026-12-21 10:00');
        $deal = $this->deal('Elşən', 'volume', '8', $line);
        $report = $this->accepted($line, '60', [$deal->id => '40']);
        $this->assertSame('320.00', $this->masterOwed($deal->performer_id, '2026-12-31')->closing);
        $this->travelTo('2027-01-11 10:00');
        $this->switchTo('manager')->post(route('reports.correct', $report->id), ['reason' => 'Səhv ölçülüb', 'form_key' => $this->key()]);
        $new = \App\Models\DailyReport::where('corrects_id', $report->id)->sole();
        $new->works()->update(['quantity' => '50']);
        $this->workedBy($new, [$deal->id => '30']);
        DB::table('daily_reports')->where('id', $new->id)->update(['status' => 'approved', 'approved_at' => now()]);
        Accruing::ofReport($new->refresh(), $report, $this->people['manager']);
        $this->assertSame(['320.00', '240.00'], [$this->masterOwed($deal->performer_id, '2026-12-31')->closing, $this->masterOwed($deal->performer_id, '2027-01-11')->closing]);
        $this->assertSame(['240.00', '0.00', '240.00', '0.00'], $this->owed($deal));
    }

    /** Whatever people do on their own day, no earlier day changes, and today is what stands on the cards. */
    public function test_no_day_that_is_over_ever_changes(): void
    {
        $seed = (int) (getenv('SEED') ?: 22);
        mt_srand($seed);
        $second = $this->makeProject('İkinci obyekt');
        $second->members()->attach(array_column($this->people, 'id'));
        $lines = [];
        foreach ([$this->project, $second] as $project) {
            foreach (range(1, 3) as $n) {
                $lines[] = $this->line((string) $n, '5000', more: ['name' => "Sətir {$n}"], project: $project);
            }
        }
        $first = $this->project;
        [$deals, $known, $done] = [[], [], []];
        $people = [$this->performer('Elşən')->id, $this->performer('Rauf')->id];
        // Whoever works here himself rents his machine out as well: one account.
        $machine = $this->machine()->id;
        for ($step = 0; $step < 45; $step++) {
            if (mt_rand(0, 2)) {
                $this->travelTo(now()->addDays(mt_rand(1, 4)));
            }
            $line = $lines[mt_rand(0, 5)];
            $this->project = $line->estimate->project_id === $first->id ? $first : $second;
            [$some, $price] = [(string) mt_rand(1, 20), (string) mt_rand(3, 14)];
            $what = mt_rand(0, 13);
            $done[] = $what;
            switch ($what) {
                case 0: case 1:
                    $this->bring($line, $some, mt_rand(0, 3) ? $price : null);
                    break;
                case 2: case 3:
                    $this->invoice([[$line, $some, $price]], [[], ['delivery' => '7.77'], ['discount' => '1.11']][mt_rand(0, 2)]);
                    break;
                case 4:
                    if ($from = ReceiptLine::where('estimate_line_id', $line->id)->orderBy('id')->get()->shuffle(mt_rand())->first()) {
                        $this->move($line, 'techizatciya', $some, ['receipt_line_id' => $from->id, 'reason' => 'Keyfiyyətsizdir']);
                    }
                    break;
                case 5:
                    $this->pay($this->bank, (string) mt_rand(5, 150), more: ['advance_project_id' => $this->project->id, 'confirm_advance' => '1']);
                    break;
                case 6:
                    $one = MoneyOperation::whereIn('kind', ['supplier_payment', 'performer_payment'])->whereNull('reverses_id')->whereDoesntHave('reversal')->orderBy('id')->get()->shuffle(mt_rand())->first();
                    $one && $this->reverse($one);
                    break;
                case 7:
                    $one = Invoice::where('status', 'posted')->orderBy('id')->get()->shuffle(mt_rand())->first();
                    $one && $this->switchTo('finance')->post(route('invoices.cancel', $one->id), ['reason' => 'Səhv sənəd']);
                    break;
                case 8:
                    $one = StockMovement::whereIn('kind', ['supplier_return', 'receipt'])->whereNull('reverses_id')->whereDoesntHave('reversal')->orderBy('id')->get()->shuffle(mt_rand())->first();
                    $one && $this->switchTo('storekeeper')->post(route('stock.reverse', $one->id), ['reason' => 'Səhv yazılıb']);
                    break;
                case 9:
                    if (! isset($deals[$line->id]) || mt_rand(0, 1)) {
                        $deals[$line->id][] = Deal::create(['project_id' => $this->project->id, 'performer_id' => $people[mt_rand(0, 1)], 'kind' => 'fixed', 'title' => 'İş', 'machine_id' => mt_rand(0, 3) ? null : $machine, 'estimate_line_id' => $line->id, 'starts_on' => '2026-11-01', 'user_id' => $this->people['director']->id]);
                    }
                    break;
                case 10: case 11:
                    if ($deals) {
                        $deal = collect($deals)->flatten()->shuffle(mt_rand())->first();
                        DB::table('accruals')->insert(['project_id' => $deal->project_id, 'deal_id' => $deal->id, 'from_on' => today(), 'to_on' => today(), 'posted_on' => today(), 'amount' => $some * 7, 'status' => 'confirmed', 'user_id' => $this->people['manager']->id, 'decided_by' => $this->people['manager']->id, 'decided_at' => now(), 'form_key' => $this->key(), 'created_at' => now()]);
                    }
                    break;
                case 12:
                    if (mt_rand(0, 1) && $one = Accrual::where('status', 'confirmed')->orderBy('id')->get()->shuffle(mt_rand())->first()?->id) {
                        app(Accruing::class)->cancel(Accrual::findOrFail($one), $this->people['director'], 'Səhv');
                    } elseif ($deals) {
                        $deal = collect($deals)->flatten()->shuffle(mt_rand())->first();
                        $this->payPerformer($deal, $this->bank, (string) mt_rand(5, 90), isConfirmed: true);
                    }
                    break;
                case 13:
                    $row = DB::table('invoice_lines')->join('invoices', 'invoices.id', '=', 'invoice_id')->where('status', 'posted')->orderBy('invoice_lines.id')->get(['invoice_lines.*'])->shuffle(mt_rand())->first();
                    if ($row !== null) {
                        $sum = BigDecimal::of($row->quantity)->multipliedBy($row->price);
                        InvoiceLineLabour::create(['invoice_line_id' => $row->id, 'estimate_line_id' => null, 'quantity' => 1, 'amount' => [null, '0', (string) $sum->multipliedBy('0.4')->toScale(2, \Brick\Math\RoundingMode::HalfUp)][mt_rand(0, 2)], 'user_id' => $this->people['finance']->id]);
                        foreach (array_filter($deals[$row->estimate_line_id] ?? [], fn (Deal $deal) => $deal->machine_id === null) as $deal) {
                            mt_rand(0, 2) && MontageAnswer::create(['deal_id' => $deal->id, 'invoice_line_id' => $row->id, 'answer' => ['same', 'shared', 'other'][mt_rand(0, 2)], 'user_id' => $this->people['manager']->id]);
                        }
                    }
                    break;
            }
            $today = today()->format('Y-m-d');
            $all = [$first->id, $second->id];
            $said = [];
            foreach ([['s', $this->supplier->id], ['p', $people[0]], ['p', $people[1]]] as [$type, $id]) {
                $said["{$type}{$id}"] = $type === 's' ? Statement::ofSupplier($id, $all) : Statement::ofPerformer($id, $all);
            }
            $wages = new Wages($all);
            foreach ($all as $project) {
                foreach ($said as $who => $statement) {
                    $id = (int) substr($who, 1);
                    if ($who[0] === 's') {
                        $debt = Debts::totals([$project], $id)["{$id}.{$project}"] ?? null;
                        $want = $debt === null ? Debts::sum([]) : $debt->invoiced->minus($debt->returned)->minus($debt->paid);
                    } else {
                        $debt = $wages->debt($id, $project);
                        $want = $debt->debt->minus($debt->advance);
                    }
                    $has = $statement->within(null, $today)[$project]->closing ?? Debts::sum([]);
                    $this->assertSame((string) $want, (string) $has, "seed {$seed}, step {$step}, {$who} in {$project}, did ".implode(' ', $done));
                    $known[$today][$who][$project] = (string) $has;
                }
            }
            foreach ($known as $day => $sums) {
                if ($day < $today) {
                    foreach ($sums as $who => $projects) {
                        foreach ($projects as $project => $sum) {
                            $this->assertSame($sum, (string) ($said[$who]->within(null, $day)[$project]->closing ?? Debts::sum([])), "seed {$seed}, step {$step} ({$what}) has changed {$day} for {$who} in {$project}, did ".implode(' ', $done));
                        }
                    }
                }
            }
        }
        $this->assertGreaterThan(10, count($known));
    }
}
