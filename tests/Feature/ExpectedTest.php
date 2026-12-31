<?php

namespace Tests\Feature;

use App\Models\Accrual;
use App\Models\Contract;
use App\Models\Deal;
use App\Models\EstimateLine;
use App\Models\ExpenseCategory;
use App\Models\ExtraMaterial;
use App\Models\Invoice;
use App\Models\InvoiceLineLabour;
use App\Models\MontageAnswer;
use App\Models\Project;
use App\Models\ReceiptLine;
use App\Support\Exact;
use App\Support\Labour\Accruing;
use App\Support\Money\Debts;
use App\Support\Money\ProjectMoney;
use App\Support\Money\Sums;
use App\Support\Summary\Choice;
use App\Support\Summary\Costs;
use App\Support\Summary\CostsReport;
use App\Support\Summary\Expected;
use App\Support\Summary\Overspent;
use App\Support\Summary\PlanFact;
use App\Support\Summary\Spent;
use App\Support\Summary\Statement;
use App\Support\Supply\Supply;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\BuildsProject;
use Tests\TestCase;

/** What a project will bring in the end, with the numbers of the check of step 22. */
class ExpectedTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:00');
        $this->buildProject();
    }

    private function signed(string $amount): void
    {
        DB::table('contracts')->where('project_id', $this->project->id)->delete();
        Contract::forceCreate(['project_id' => $this->project->id, 'amount' => $amount, 'estimate_amount' => $amount, 'budget' => '0', 'unpriced' => 0, 'user_id' => $this->people['director']->id, ...$this->contractForm()] + []);
        DB::table('contracts')->where('project_id', $this->project->id)->update(['amount' => $amount]);
    }

    /** Written in a category that pays people, as before step 18. */
    private function pay(string $amount, ?EstimateLine $line = null, string $category = 'İş haqqı'): void
    {
        $expense = $this->spend($amount, ['category_id' => ExpenseCategory::where('name', $category)->value('id')]);
        DB::table('expenses')->where('id', $expense->id)->update(['estimate_line_id' => $line?->id]);
    }

    /** @return array<string, string|int|null> the lines of the page; the same is counted by hand here, and every manat of the cost has its place */
    private function expected(?string $contract = null, ?Project $project = null): array
    {
        if ($contract !== null) {
            $this->signed($contract);
        }
        $project = Project::findOrFail($project->id ?? $this->project->id);
        $sums = new Sums([$project->id]);
        $money = new ProjectMoney($project, $sums);
        $found = (new Expected([$project->id], $sums))->of($project, $money);
        $this->assertSame($this->byHand($project, $sums), $found === null ? null : array_map(strval(...), array_intersect_key((array) $found, array_flip(['purchase', 'work', 'owing', 'out', 'unknown', 'result']))));
        $this->assertEveryManatHasItsPlace($project, $sums, $money);
        // Beside another project it is the same.
        $two = Project::where('id', '!=', $project->id)->value('id');
        if ($two && $found) {
            $this->assertSame((string) $found->result, (string) (new Expected([$two, $project->id], new Sums([$two, $project->id])))->of($project)->result);
        }

        return $found === null ? [] : array_map(fn ($value) => $value instanceof BigDecimal ? (string) $value : $value, (array) $found);
    }

    private function assertEveryManatHasItsPlace(Project $project, Sums $sums, ProjectMoney $money): void
    {
        $cost = (string) ($money->cost() ?? Debts::sum([]));
        $rows = new PlanFact(Project::with(['sites', 'estimates'])->find($project->id), $sums);
        $this->assertSame($cost, (string) Debts::sum([$rows->total()->fact, ...array_column($rows->removed(), 'fact'), ...$rows->below()]));
        // Where the whole cost is known, no part of it is unknown.
        $lacks = [...array_filter(array_column([...$rows->rows(), ...$rows->removed()], 'isPart')), ...$rows->lacking];
        $this->assertTrue($money->isPart() || $lacks === []);
        $costs = new Costs([$project->id], $sums);
        $this->assertSame($cost, (string) $costs->total());
        // The rough sum that stands before the daily look at the plan is never too small.
        $this->assertTrue((Overspent::atMost([$project->id])[$project->id] ?? BigDecimal::zero())->isGreaterThanOrEqualTo($cost));
        // Kind by kind, and document by document.
        $all = [...array_filter(array_column($costs->largest(), 'amount')), ...array_column($costs->beside(), 'amount'), ...array_filter(array_column($costs->montage(), 'amount')), ...DB::query()->fromSub($costs->documents(), 'd')->get([Exact::shown('coins', 2, 'amount')])->map(fn (object $row) => decimal($row->amount))];
        $this->assertSame($cost, (string) Debts::sum($all)->toScale(2));
        // What belongs to no line opens as one, too.
        $spent = new Spent($project->id, $sums);
        $spent->lines();
        $below = ['outside' => $spent->outside, ...(array) $spent->loose(), 'beside' => $money->beside];
        $this->assertSame((string) Debts::sum($below), (string) (new Costs([$project->id], $sums, isLoose: true))->total());
        // And each row of it opens its own sum.
        foreach ($below as $whose => $sum) {
            $this->assertSame((string) $sum, (string) (new Costs([$project->id], $sums, isLoose: true, whose: $whose))->total(), $whose);
        }
        // Every line of the estimate opens its own costs.
        [$became, $parents] = [$sums->became($project->id), $sums->parents($project->id)];
        foreach ($rows->rows() as $row) {
            $extras = array_map(fn (string $ref) => (int) substr($ref, 1), array_keys(array_filter($became + $parents, fn (int $line) => $line === $row->line->id)));
            $this->assertSame((string) $row->fact, (string) (new Costs([$project->id], $sums, items: ['lines' => [$row->line->id], 'extras' => $extras]))->total());
        }
        // Those that are not in the estimate any more have one row, and it opens the same sum.
        $removed = new CostsReport(new Choice(new Request(['layihe' => (string) $project->id, 'dovr' => 'butun', 'movqe' => CostsReport::REMOVED]), $this->people['director'], []));
        $this->assertSame((string) Debts::sum(array_column($rows->removed(), 'fact')), (string) $removed->costs()->total());
    }

    /** Another way to the same: line by line, as a person would do it on paper. */
    private function byHand(Project $project, Sums $sums): ?array
    {
        $lines = EstimateLine::whereIn('estimate_id', $project->estimates()->pluck('id'))->orderBy('id')->get()->keyBy('id');
        $zero = BigDecimal::zero();
        $money = fn (BigDecimal $sum) => $sum->toScale(2, RoundingMode::HalfUp);
        $positive = fn (BigDecimal $sum) => BigDecimal::max($sum, 0);
        $done = $used = $hand = $labour = $other = $ahead = $early = [];
        foreach (DB::table('report_works')->join('daily_reports', 'daily_reports.id', '=', 'report_id')->where('project_id', $project->id)->where('status', 'approved')->whereNotIn('daily_reports.id', DB::table('daily_reports')->where('status', 'approved')->whereNotNull('corrects_id')->select('corrects_id'))->get() as $row) {
            $done[$row->estimate_line_id] = decimal($row->quantity)->plus(decimal($row->extra_quantity))->plus($done[$row->estimate_line_id] ?? 0);
        }
        $became = DB::table('extra_materials')->whereNotNull('line_id')->pluck('line_id', 'id');
        foreach (Supply::stock($project->id) as $ref => $item) {
            $line = str_starts_with((string) $ref, 'e') ? $became[(int) substr($ref, 1)] ?? null : (int) $ref;
            if ($line !== null) {
                [$hand[$line], $used[$line]] = [$item->onHand()->plus($hand[$line] ?? 0), $item->used()->plus($used[$line] ?? 0)];
            }
        }
        $split = $sums->wages()->split($project->id);
        foreach ($split->lines as $line => $amount) {
            $labour[$line] = $amount;
        }
        foreach ($split->ahead as $line => $some) {
            foreach ($some as $one) {
                [$ahead[$line], $early[$line]] = [BigDecimal::max($ahead[$line] ?? 0, $one->volume), $one->amount->plus($early[$line] ?? 0)];
            }
        }
        $loose = $split->people;
        foreach (DB::table('expenses')->join('expense_categories', 'expense_categories.id', '=', 'category_id')->where('project_id', $project->id)->whereNull('cancelled_at')->get(['estimate_line_id', 'covers', 'expenses.amount']) as $row) {
            if ($row->estimate_line_id === null) {
                $loose = $row->covers === 'labour' ? $loose->plus(decimal($row->amount)) : $loose;
            } elseif (! in_array($row->covers, ['labour', 'machine', 'fuel', 'operator'], true)) {
                $other[$row->estimate_line_id] = decimal($row->amount)->plus($other[$row->estimate_line_id] ?? 0);
            } else {
                $labour[$row->estimate_line_id] = decimal($row->amount)->plus($labour[$row->estimate_line_id] ?? 0);
            }
        }
        $first = DB::table('change_lines')->whereNotNull('from_line_id')->whereNotNull('estimate_line_id')->orderBy('id')->pluck('from_line_id', 'estimate_line_id')->all();
        $root = function (int $line) use ($first): int {
            while (isset($first[$line])) {
                $line = $first[$line];
            }

            return $line;
        };
        $families = $lines->groupBy(fn (EstimateLine $line) => $root($line->id));
        $lack = [];
        foreach ($families as $family) {
            $sum = fn (array $of) => $family->reduce(fn (BigDecimal $all, EstimateLine $line) => $all->plus($of[$line->id] ?? 0), BigDecimal::zero());
            $free = $sum($hand);
            if ($family->contains(fn (EstimateLine $line) => isset($done[$line->id]))) {
                // Done, but what it took is not written yet: so much of what lies there is not there any more.
                $free = $positive($free->minus($positive($sum($done)->minus($sum($used)))));
            } else {
                $free = $free->plus($sum($used));
            }
            foreach ($family as $line) {
                $need = $line->removed_in === null ? $positive(decimal($line->quantity)->minus($done[$line->id] ?? 0)) : $zero;
                $taken = BigDecimal::min($need, $free);
                [$lack[$line->id], $free] = [$need->minus($taken), $free->minus($taken)];
            }
        }
        [$isGoing, $isClosed] = [! in_array($project->status, ['handed', 'closed'], true), $project->status === 'closed'];
        $sums_ = ['purchase' => $zero, 'work' => $zero, 'owing' => $zero, 'out' => $zero];
        $unknown = $priced = 0;
        $sale = $zero;
        foreach ($lines as $id => $line) {
            $quantity = $line->removed_in === null ? decimal($line->quantity) : $zero;
            [$buy, $pay] = [$line->purchase_price ?? ($line->kind === 'work' ? '0' : null), $line->labor_price];
            [$d, $l, $o] = [$done[$id] ?? $zero, $labour[$id] ?? $zero, $other[$id] ?? $zero];
            $worth = $money($quantity->multipliedBy(decimal($line->sale_price)));
            $sale = $sale->plus($worth);
            $priced += $line->removed_in === null && ($line->purchase_price !== null || $line->labor_price !== null) ? 1 : 0;
            $lacking = $isGoing ? $lack[$id] : $zero;
            $todo = $isGoing ? $positive($quantity->minus(BigDecimal::max($d, BigDecimal::min($ahead[$id] ?? 0, $quantity)))) : $zero;
            if ($lacking->isPositive() && $buy === null || $pay === null && ($todo->isPositive() || $d->isPositive() && ! $isClosed)) {
                $unknown++;
                $has = $l->plus($o);
                foreach (Supply::stock($project->id) as $ref => $item) {
                    if ((str_starts_with((string) $ref, 'e') ? $became[(int) substr($ref, 1)] ?? null : (int) $ref) === $id) {
                        $has = $has->plus($item->value() ?? 0)->plus($item->usedValue() ?? 0)->plus($item->lostValue() ?? 0);
                    }
                }
                foreach (Supply::stock($project->id) as $ref => $item) {
                    if (str_starts_with((string) $ref, 'e') && ! isset($became[(int) substr($ref, 1)]) && ExtraMaterial::find((int) substr($ref, 1))->parent_line_id === $id) {
                        $has = $has->plus($item->usedValue() ?? 0)->plus($item->lostValue() ?? 0);
                    }
                }
                $sums_['out'] = $sums_['out']->plus($positive($worth->minus($has)));

                continue;
            }
            [$buys, $builds] = [$money($lacking->multipliedBy($buy ?? 0)), $money($todo->multipliedBy($pay ?? 0))];
            $isMoved = isset($used[$id]);
            if (isset($done[$id])) {
                $sums_['owing'] = $isClosed ? $sums_['owing'] : $sums_['owing']->plus($positive($money($d->multipliedBy($pay ?? 0))->minus($l)));
            } else {
                // Nothing is said about it in any report: what was written for it already is a part of it.
                $paid = ($isMoved ? $l : $l->plus($o))->minus($early[$id] ?? 0);
                $buys = $isMoved ? $buys : $positive($buys->minus($positive($paid->minus($builds))));
                $builds = $positive($builds->minus($paid));
            }
            $sums_['purchase'] = $sums_['purchase']->plus($buys);
            $sums_['work'] = $sums_['work']->plus($builds);
        }
        if (! $priced) {
            return null;
        }
        $sums_['owing'] = $positive($sums_['owing']->minus($loose));
        $sums_ = array_map(fn (BigDecimal $one) => $one->toScale(2), $sums_);
        $one = new ProjectMoney($project);
        $result = BigDecimal::of(DB::table('contracts')->where('project_id', $project->id)->value('amount') ?? $sale)->minus($one->cost() ?? 0)->minus($one->stockValue() ?? 0)->minus(Debts::sum($sums_));

        return array_map(strval(...), [...$sums_, 'unknown' => $unknown, 'result' => $result->toScale(2)]);
    }

    /** 100 m2 of roof at 12 + 5, sold at 22. */
    private function roof(string $price, string $bought, string $used, string $done, string $paid): EstimateLine
    {
        $line = $this->line('1', '100');
        $this->receive($this->ordered($line, $bought, $price, $bought > 100 ? ['excess_reason' => 'Çox lazımdır'] : []), $bought);
        $this->move($line, 'ver', $bought)->assertSessionHasNoErrors();
        if ($used) {
            $this->useOnSite($line, $used);
        }
        $this->approve($this->reported([[$line, $done]]))->assertSessionHasNoErrors();
        $this->pay($paid, $line);

        return $line;
    }

    /** @param array<string, string|int> $wanted */
    private function assertExpected(array $wanted, array $found): void
    {
        $this->assertSame($wanted, array_map(fn (string $what) => $found[$what], array_combine(array_keys($wanted), array_keys($wanted))));
    }

    public function test_every_manat_is_in_it_once(): void
    {
        $this->roof('12', '100', '60', '60', '300');
        $this->assertExpected(['contract' => '2200.00', 'cost' => '1020.00', 'hand' => '480.00', 'purchase' => '0.00', 'work' => '200.00', 'owing' => '0.00', 'isPart' => false, 'result' => '500.00'], $this->expected('2200'));
        // Nothing was signed: what the estimates are sold for.
        DB::table('contracts')->delete();
        $this->assertExpected(['isSigned' => false, 'contract' => '2200.00', 'result' => '500.00'], $this->expected());
    }

    public function test_too_much_used_or_bought_too_dear(): void
    {
        $line = $this->roof('12', '100', '70', '60', '300');
        $this->assertExpected(['cost' => '1140.00', 'hand' => '360.00', 'purchase' => '120.00', 'result' => '380.00'], $this->expected('2200'));
        DB::table('receipt_lines')->update(['price' => '14']);
        DB::table('stock_movements')->where('kind', 'use')->update(['quantity' => '60']);
        $this->assertExpected(['result' => '300.00'], $this->expected());
        DB::table('receipt_lines')->update(['price' => '15']);
        $this->assertExpected(['result' => '200.00'], $this->expected());
        // The material is not written in the report yet, although the work is done: it lies there only on paper.
        DB::table('receipt_lines')->update(['price' => '12']);
        DB::table('stock_movements')->where('kind', 'use')->delete();
        $this->assertExpected(['cost' => '300.00', 'hand' => '1200.00', 'purchase' => '0.00', 'result' => '500.00'], $this->expected());
        $this->move($line, 'silinme', '10', ['reason' => 'Sınıb', 'place' => 'site', 'sure' => 1])->assertSessionHasNoErrors();
        $this->assertExpected(['cost' => '420.00', 'hand' => '1080.00', 'purchase' => '120.00', 'result' => '380.00'], $this->expected());
    }

    public function test_more_done_than_the_estimate_says(): void
    {
        $line = $this->roof('12', '120', '120', '100', '600');
        DB::table('report_works')->update(['extra_quantity' => '20']);
        $this->assertExpected(['cost' => '2040.00', 'hand' => '0.00', 'purchase' => '0.00', 'work' => '0.00', 'owing' => '0.00', 'result' => '160.00'], $this->expected('2200'));
        $this->assertSame('100.0000', $line->refresh()->quantity);
    }

    public function test_a_loss_is_a_cost_and_has_to_be_bought_again(): void
    {
        $line = $this->line('1', '100');
        $this->receive($this->ordered($line, '100', '12'), '100');
        $this->move($line, 'silinme', '10', ['reason' => 'Sınıb', 'place' => 'stock', 'sure' => 1])->assertSessionHasNoErrors();
        $this->move($line, 'ver', '90')->assertSessionHasNoErrors();
        $this->useOnSite($line, '60');
        $this->approve($this->reported([[$line, '60']]))->assertSessionHasNoErrors();
        $this->pay('300', $line);
        $this->assertExpected(['cost' => '1140.00', 'hand' => '360.00', 'purchase' => '120.00', 'result' => '380.00'], $this->expected('2200'));
        $money = new ProjectMoney($this->project);
        $this->assertSame(['720.00', '120.00'], [(string) $money->used(), (string) $money->lost()]);
    }

    public function test_material_and_its_work_in_two_lines(): void
    {
        $tiles = $this->line('1', '100', more: ['name' => 'Kafel', 'kind' => 'material', 'purchase_price' => '10', 'labor_price' => '0', 'sale_price' => '15']);
        $laying = $this->line('2', '100', more: ['name' => 'Kafel döşənməsi', 'kind' => 'work', 'purchase_price' => null, 'labor_price' => '5', 'sale_price' => '8']);
        $this->receive($this->ordered($tiles, '100', '10'), '100');
        $this->move($tiles, 'ver', '100')->assertSessionHasNoErrors();
        $this->useOnSite($tiles, '60');
        $this->approve($this->reported([[$laying, '60']]))->assertSessionHasNoErrors();
        $this->pay('300', $laying);
        $this->assertExpected(['cost' => '900.00', 'hand' => '400.00', 'purchase' => '0.00', 'work' => '200.00', 'result' => '800.00'], $this->expected('2300'));
    }

    public function test_work_that_nobody_was_charged_for_yet(): void
    {
        $work = $this->line('1', '500', more: ['name' => 'Suvaq', 'kind' => 'work', 'purchase_price' => null, 'labor_price' => '8', 'sale_price' => '10']);
        $cement = $this->line('2', '200', more: ['name' => 'Sement', 'kind' => 'material', 'unit' => 'kisə', 'purchase_price' => '9', 'labor_price' => '0', 'sale_price' => '15']);
        $this->receive($this->ordered($cement, '200', '9'), '200');
        $this->move($cement, 'ver', '200')->assertSessionHasNoErrors();
        $this->useOnSite($cement, '200');
        $this->approve($this->reported([[$work, '500']]))->assertSessionHasNoErrors();
        $this->accrue($this->deal('Elşən', 'volume', '8', $work), '180');
        $this->assertExpected(['cost' => '3240.00', 'owing' => '2560.00', 'result' => '2200.00'], $this->expected('8000'));
        // A salary without a line did some of that work.
        $this->pay('1000');
        $this->assertExpected(['cost' => '4240.00', 'owing' => '1560.00', 'result' => '2200.00'], $this->expected());
        $this->project->update(['status' => 'handed']);
        $this->assertExpected(['owing' => '1560.00', 'result' => '2200.00'], $this->expected());
        // Closed: nobody writes anything any more.
        $this->project->update(['status' => 'closed']);
        $this->assertExpected(['owing' => '0.00', 'result' => '3760.00'], $this->expected());
    }

    public function test_a_line_that_no_report_speaks_of(): void
    {
        $line = $this->line('1', '1', more: ['name' => 'Nəqliyyat', 'kind' => 'work', 'unit' => 'dəst', 'purchase_price' => null, 'labor_price' => '5000', 'sale_price' => '6000']);
        $this->pay('4800', $line, 'Nəqliyyat');
        $this->assertExpected(['cost' => '4800.00', 'work' => '200.00', 'result' => '1000.00'], $this->expected('6000'));
        $this->pay('300', $line, 'Nəqliyyat');
        $this->assertExpected(['cost' => '5100.00', 'work' => '0.00', 'result' => '900.00'], $this->expected());
    }

    public function test_lines_without_a_price_bring_nothing_yet(): void
    {
        $this->line('1', '1000', more: ['name' => 'Beton', 'purchase_price' => '80', 'labor_price' => '20', 'sale_price' => '120']);
        foreach (range(1, 30) as $n) {
            $this->line((string) ($n + 1), '10', more: ['name' => "Pəncərə {$n}", 'purchase_price' => null, 'sale_price' => $n <= 20 ? '266.67' : '266.66']);
        }
        $this->assertExpected(['purchase' => '80000.00', 'work' => '20000.00', 'out' => '80000.00', 'unknown' => 30, 'unknownSale' => '80000.00', 'isPart' => true, 'result' => '20000.00'], $this->expected('200000'));
        $line = EstimateLine::where('name', 'Pəncərə 1')->sole();
        $this->pay('2000', $line, 'Nəqliyyat');
        $this->assertExpected(['cost' => '2000.00', 'out' => '78000.00', 'result' => '20000.00'], $this->expected());
        // It has cost more than it is sold for: that is not hidden.
        $this->pay('1000', $line, 'Nəqliyyat');
        $this->assertExpected(['cost' => '3000.00', 'out' => '77333.30', 'result' => '19666.70'], $this->expected());
        $this->project->update(['status' => 'handed']);
        $this->assertExpected(['purchase' => '0.00', 'work' => '0.00', 'out' => '0.00', 'unknown' => 0, 'result' => '197000.00'], $this->expected());
        // Not one line has a price: nobody knows anything.
        DB::table('estimate_lines')->update(['purchase_price' => null, 'labor_price' => null]);
        $this->assertSame([], $this->expected());
    }

    /** @return array{EstimateLine, EstimateLine} a line and what goes on at another price */
    private function goesOn(EstimateLine $line, string $quantity, string $price): EstimateLine
    {
        $more = $this->line('22', $quantity, more: ['name' => 'Dam örtüyü, davamı', 'sale_price' => $price]);
        $change = DB::table('changes')->insertGetId(['project_id' => $this->project->id, 'number' => 1, 'status' => 'approved', 'what' => 'Dam böyüyür', 'asked_by' => 'customer', 'days' => 0, 'amount' => '0', 'user_id' => $this->people['manager']->id, 'form_key' => $this->key()]);
        DB::table('change_lines')->insert(['change_id' => $change, 'estimate_id' => $line->estimate_id, 'estimate_line_id' => $more->id, 'from_line_id' => $line->id, 'what' => 'new', 'unit' => 'm²', 'quantity' => $quantity]);

        return $more;
    }

    public function test_one_line_at_two_prices(): void
    {
        $line = $this->line('1', '100');
        $this->receive($this->ordered($line, '140', '12', ['excess_reason' => 'Çox lazımdır']), '140');
        $this->move($line, 'ver', '140')->assertSessionHasNoErrors();
        $this->useOnSite($line, '100');
        $this->approve($this->reported([[$line, '100']], daysAgo: 1))->assertSessionHasNoErrors();
        $this->pay('500', $line);
        $more = $this->goesOn($line, '40', '25');
        $this->assertExpected(['purchase' => '0.00', 'hand' => '480.00', 'work' => '200.00', 'result' => '820.00'], $this->expected('3200'));
        // 20 of the second are done, and what they took is not written yet.
        $this->approve($this->reported([[$more, '20']]))->assertSessionHasNoErrors();
        $this->assertExpected(['purchase' => '0.00', 'hand' => '480.00', 'work' => '100.00', 'owing' => '100.00', 'result' => '820.00'], $this->expected());
        $this->move($line, 'silinme', '20', ['reason' => 'Sınıb', 'place' => 'site', 'sure' => 1])->assertSessionHasNoErrors();
        $this->assertExpected(['purchase' => '240.00', 'hand' => '240.00', 'result' => '580.00'], $this->expected());
    }

    public function test_outside_material_that_has_become_a_line(): void
    {
        $extra = ExtraMaterial::create(['project_id' => $this->project->id, 'site_id' => $this->line('9', '1', more: ['name' => 'Vint', 'purchase_price' => '0', 'labor_price' => '0', 'sale_price' => '0'])->site_id, 'name' => 'Membran', 'unit' => 'm²', 'reason' => 'Lazımdır', 'user_id' => $this->people['pricer']->id]);
        $this->bring($extra, '100', '12');
        $this->switchTo('estimator')->post(route('extras.approve', $extra->id));
        $this->move($extra, 'ver', '100')->assertSessionHasNoErrors();
        $line = $this->line('3', '130', more: ['name' => 'Membran']);
        $this->assertExpected(['purchase' => '1560.00'], $this->expected('2860'));
        DB::table('extra_materials')->where('id', $extra->id)->update(['line_id' => $line->id]);
        $this->assertExpected(['purchase' => '360.00', 'hand' => '1200.00', 'work' => '650.00', 'result' => '650.00'], $this->expected());
        $this->approve($this->reported([[$line, '40']]))->assertSessionHasNoErrors();
        $this->assertExpected(['purchase' => '360.00', 'hand' => '1200.00', 'work' => '450.00', 'owing' => '200.00', 'result' => '650.00'], $this->expected());
        $this->useOnSite($line, '30');
    }

    public function test_the_price_of_the_invoice_goes_before_the_order(): void
    {
        $line = $this->line('1', '100');
        $this->receive($this->ordered($line, '100', '10'), '100');
        $invoice = $this->invoice([[$line, '100', '12']], ['delivery' => '300']);
        $this->move($line, 'ver', '100')->assertSessionHasNoErrors();
        $this->useOnSite($line, '100');
        $money = new ProjectMoney($this->project);
        $this->assertSame(['1500.00', '1500.00', '1200.00', '300.00'], [(string) $money->invoiced, (string) $money->cost(), (string) $money->used(), (string) $money->beside]);
        $this->assertExpected(['cost' => '1500.00'], $this->expected('2200'));
        $this->switchTo('finance')->post(route('invoices.cancel', $invoice->id), ['reason' => 'Səhv sənəd'])->assertSessionHasNoErrors();
        $this->assertExpected(['cost' => '1000.00'], $this->expected());
    }

    /** Installation in the price of the goods: 900 = 600 + 300. */
    private function packed(object $invoice, EstimateLine $line, string $quantity, string $amount): void
    {
        DB::table('invoice_line_labours')->insert(['invoice_line_id' => $invoice->lines()->sole()->id, 'estimate_line_id' => $line->id, 'quantity' => $quantity, 'amount' => $amount, 'user_id' => $this->people['finance']->id]);
    }

    public function test_installation_paid_ahead(): void
    {
        $windows = $this->line('1', '10', more: ['name' => 'Pəncərə', 'unit' => 'ədəd', 'purchase_price' => '60', 'labor_price' => '30', 'sale_price' => '120']);
        $this->receive($this->ordered($windows, '10', '90'), '10');
        $this->packed($this->invoice([[$windows, '10', '90']]), $windows, '10', '300');
        $this->move($windows, 'ver', '10')->assertSessionHasNoErrors();
        $this->useOnSite($windows, '4');
        $this->approve($this->reported([[$windows, '4']]))->assertSessionHasNoErrors();
        $this->assertExpected(['cost' => '540.00', 'hand' => '360.00', 'purchase' => '0.00', 'work' => '0.00', 'owing' => '0.00', 'result' => '300.00'], $this->expected('1200'));
        // 180 of the installation is paid for windows that nobody has put in yet.
        $this->assertSame(['360.00', '540.00', '180.00', '0.00', '120.00'], $this->row($windows, 'planned', 'fact', 'ahead', 'difference', 'result'));
        // 360 - (540 - 180) = 0: whoever reads only the figures on top has to find it there as well.
        $this->switchTo('director')->get(route('summary.plan', ['layihe' => $this->project->id]))->assertSeeInOrder(['Görülən işin planı', '360,00', 'Mövqelər üzrə faktiki', '540,00', 'Qabaqcadan hesablanıb', '180,00', 'Fərq', '0,00', 'Bina']);
    }

    public function test_a_finished_stage_stands_for_a_part_of_the_line(): void
    {
        $line = $this->line('1', '100', more: ['kind' => 'work', 'purchase_price' => null, 'labor_price' => '10', 'sale_price' => '16']);
        $deal = $this->deal('Elşən', 'fixed', '800', $line);
        $this->assertExpected(['work' => '1000.00', 'result' => '600.00'], $this->expected('1600'));
        // Agreed for 800 instead of 1 000, and all of it is accrued: nothing is left to be done, so 200 are saved.
        $this->accrue($deal, who: 'director');
        $this->assertExpected(['cost' => '800.00', 'work' => '0.00', 'result' => '800.00'], $this->expected());
        $this->approve($this->reported([[$line, '30']]))->assertSessionHasNoErrors();
        $this->assertExpected(['cost' => '800.00', 'work' => '0.00', 'owing' => '0.00', 'result' => '800.00'], $this->expected());
        $this->assertSame(1, Deal::count());
    }

    public function test_pay_and_machines_without_a_line(): void
    {
        $line = $this->line('1', '500', more: ['kind' => 'work', 'purchase_price' => null, 'labor_price' => '8', 'sale_price' => '10']);
        $this->approve($this->reported([[$line, '300']]))->assertSessionHasNoErrors();
        $deal = $this->deal('Elşən', 'fixed', '1500', null, ['title' => 'Qarovul']);
        $accrual = $this->accrue($deal, who: 'director');
        // Done 300 x 8 = 2 400, and 1 500 of pay may belong to it.
        $this->assertExpected(['cost' => '1500.00', 'work' => '1600.00', 'owing' => '900.00', 'result' => '1000.00'], $this->expected('5000'));
        // The lines behind that figure are more than it: what was taken off stands among them, or nobody can add it up.
        $said = $this->said($this->switchTo('director')->get(route('projects.result', [$this->project->id, 'hisse' => 'owing']))->assertOk());
        $this->assertStringContainsString('Görülüb, hələ hesablanmayıb −900,00', $said);
        $this->assertMatchesRegularExpression('/görülüb: 300 m² 2 400,00 Bölünməyib .* −1 500,00$/u', $said);
        // Shared out: 900 to the line, 400 to a building, 200 to nobody. An older division does not count any more.
        foreach ([['estimate_line_id' => $line->id, 'amount' => '100', 'replaced_at' => now()], ['estimate_line_id' => $line->id, 'amount' => '900'], ['site_id' => $line->site_id, 'amount' => '400']] as $share) {
            DB::table('accrual_shares')->insert(['accrual_id' => $accrual->id, 'user_id' => $this->people['manager']->id, ...$share]);
        }
        $this->assertExpected(['cost' => '1500.00', 'owing' => '900.00', 'result' => '1000.00'], $this->expected());
        // The same sum for a machine is a cost beside the work.
        DB::table('accrual_shares')->delete();
        DB::table('deals')->update(['machine_id' => DB::table('machines')->insertGetId(['kind' => 'Kran', 'user_id' => $this->people['manager']->id])]);
        $this->assertExpected(['cost' => '1500.00', 'owing' => '2400.00', 'result' => '-500.00'], $this->expected());
    }

    /** Hours, trips and a whole sum, written on the pages: each of them is once in the cost and once on the account of the owner, and what was divided stands at its line. */
    public function test_machines_by_the_hour_by_the_trip_and_for_a_whole_sum(): void
    {
        $line = $this->line('1', '500', more: ['kind' => 'work', 'purchase_price' => null, 'labor_price' => '8', 'sale_price' => '10']);
        $this->approve($this->reported([[$line, '300']]))->assertSessionHasNoErrors();
        $deals = [];
        foreach ([['Ekskavator', 'hour', '50'], ['Yük maşını', 'trip', '40'], ['Kran', 'fixed', '900']] as $at => [$kind, $way, $price]) {
            $deals[$way] = $deal = $this->came($kind, more: ['number' => "10-AB-12{$at}", 'came_on' => '2026-12-21']);
            $way === 'hour' || $this->rewriteMachine($deal, ['way' => $way])->assertSessionHasNoErrors();
            $this->price($deal, $price, '2026-12-21')->assertSessionHasNoErrors();
        }
        $this->worked([$deals['hour']->id => '6', $deals['trip']->id => '3', $deals['fixed']->id => '8'], 1);
        // 6 × 50 and 3 × 40. The whole sum is owed when somebody says so, and never by the hour.
        $this->assertExpected(['cost' => '420.00', 'work' => '1600.00', 'owing' => '2400.00', 'result' => '580.00'], $this->expected('5000'));
        $this->accrue($deals['fixed'], who: 'director');
        $this->assertExpected(['cost' => '1320.00', 'owing' => '2400.00', 'result' => '-320.00'], $this->expected());
        $this->assertSame(['0.00', '0.00'], $this->row($line, 'work', 'fact'));

        // The digger has dug for this line: 300 of its 2 400 are paid with that.
        $hours = Accrual::where('deal_id', $deals['hour']->id)->sole();
        app(Accruing::class)->divide($hours, $this->people['finance'], [['estimate_line_id' => $line->id, 'amount' => '300']], Accruing::version($hours));
        $this->assertExpected(['cost' => '1320.00', 'owing' => '2100.00', 'result' => '-20.00'], $this->expected());
        $this->assertSame(['300.00', '300.00'], $this->row($line, 'work', 'fact'));

        // One owner, one account: all three together, less what he was paid.
        $owner = $deals['hour']->performer_id;
        $this->payPerformer($deals['trip'], $this->account(), '200');
        $account = Statement::ofPerformer($owner, [$this->project->id])->within(null, '2026-12-31')[$this->project->id];
        $this->assertSame([$owner, '1120.00', '1120.00'], [$deals['fixed']->performer_id, (string) $account->closing, $this->owed($deals['hour'])[2]]);
        $costs = $this->said($this->switchTo('director')->get(route('summary.costs', ['layihe' => $this->project->id, 'dovr' => 'butun', 'nov' => 'texnika']))->assertOk());
        $this->assertStringContainsString('Növ: Texnika Cəmi, AZN 1 320,00', $costs);
        foreach (['Ekskavator, 10-AB-120', 'Yük maşını, 10-AB-121', 'Kran, 10-AB-122'] as $machine) {
            $this->assertStringContainsString($machine, $costs);
        }
        $this->assertStringContainsString('1 120,00', $this->said($this->get(route('summary.statement', ['layihe' => $this->project->id, 'kim' => "u{$owner}", 'dovr' => 'butun']))->assertOk()));
    }

    /** An approved report, perhaps one that corrects another. */
    private function done(EstimateLine $line, string $quantity, ?int $corrects = null): void
    {
        $report = DB::table('daily_reports')->insertGetId(['project_id' => $this->project->id, 'site_id' => $line->site_id, 'user_id' => $this->people['foreman']->id, 'work_date' => today(), 'weather' => 'clear', 'workers' => 1, 'status' => 'approved', 'corrects_id' => $corrects, 'form_key' => $this->key()]);
        DB::table('report_works')->insert(['report_id' => $report, 'estimate_line_id' => $line->id, 'quantity' => $quantity, 'extra_quantity' => mt_rand(0, 2)]);
    }

    /** @return array<string, ?string> of one line, only what is asked for */
    private function row(EstimateLine $line, string ...$what): array
    {
        $rows = (new PlanFact(Project::with(['sites', 'estimates'])->find($this->project->id), new Sums([$this->project->id])))->rows();
        $row = array_values(array_filter($rows, fn (object $row) => $row->line->id === $line->id))[0];

        return array_map(fn (string $one) => $row->{$one} instanceof BigDecimal ? (string) $row->{$one} : $row->{$one}, $what);
    }

    public function test_what_is_done_beside_what_it_should_have_cost(): void
    {
        $line = $this->roof('12', '100', '60', '60', '300');
        $of = ['plan', 'planned', 'fact', 'difference', 'sold', 'result', 'note'];
        $this->assertSame(['1700.00', '1020.00', '1020.00', '0.00', '1320.00', '300.00', null], $this->row($line, ...$of));
        DB::table('stock_movements')->where('kind', 'use')->update(['quantity' => '70']);
        $this->assertSame(['1700.00', '1020.00', '1140.00', '-120.00', '1320.00', '180.00', null], $this->row($line, ...$of));
        // Something was spent, and no report speaks of it; and the other way round.
        DB::table('report_works')->delete();
        $this->assertSame(['0.00', '1140.00', '-1140.00', '0.00', '-1140.00', 'hesabatda yoxdur'], $this->row($line, ...array_slice($of, 1)));
        $other = $this->line('2', '10');
        $this->approve($this->reported([[$other, '4']], daysAgo: 1))->assertSessionHasNoErrors();
        $this->assertSame(['68.00', '0.00', '68.00', '88.00', '88.00', 'xərc yazılmayıb'], $this->row($other, ...array_slice($of, 1)));
        // A price that nobody has written is no zero.
        $other->forceFill(['labor_price' => null])->save();
        $this->assertSame([null, null, '0.00', null, '88.00', '88.00', 'xərc yazılmayıb'], $this->row($other, ...$of));
    }

    public function test_the_result_of_what_is_done(): void
    {
        $tiles = $this->line('1', '100', more: ['name' => 'Kafel', 'kind' => 'material', 'purchase_price' => '10', 'labor_price' => '0', 'sale_price' => '15']);
        $laying = $this->line('2', '100', more: ['name' => 'Kafel döşənməsi', 'kind' => 'work', 'purchase_price' => null, 'labor_price' => '5', 'sale_price' => '8']);
        $this->receive($this->ordered($tiles, '100', '10'), '100');
        $this->move($tiles, 'ver', '100')->assertSessionHasNoErrors();
        $this->useOnSite($tiles, '60');
        $this->approve($this->reported([[$laying, '60']]))->assertSessionHasNoErrors();
        $this->pay('300', $laying);
        $this->assertSame(['60.0000', '600.00', '900.00', '300.00'], $this->row($tiles, 'done', 'fact', 'sold', 'result'));
        $all = (new PlanFact(Project::with(['sites', 'estimates'])->find($this->project->id), new Sums([$this->project->id])))->total();
        $this->assertSame(['900.00', '900.00', '1380.00', '480.00'], [(string) $all->planned, (string) $all->fact, (string) $all->sold, (string) $all->result]);
    }

    public function test_costs_of_all_kinds_are_the_cost_of_the_project(): void
    {
        $line = $this->line('1', '1000', more: ['kind' => 'work', 'purchase_price' => null, 'labor_price' => '8', 'sale_price' => '10']);
        $gone = $this->line('2', '1000', more: ['name' => 'Köhnə divar', 'kind' => 'work', 'purchase_price' => null, 'labor_price' => '8', 'sale_price' => '10']);
        $this->pay('6000', $line);
        $this->pay('1000', null, 'Nəqliyyat');
        $this->accrue($this->deal('Elşən', 'fixed', '1500', null, ['title' => 'Qarovul']), who: 'director');
        $extra = ExtraMaterial::create(['project_id' => $this->project->id, 'site_id' => $line->site_id, 'name' => 'Vint', 'unit' => 'm²', 'reason' => 'Lazımdır', 'user_id' => $this->people['pricer']->id]);
        $this->bring($extra, '50', '10');
        $this->switchTo('estimator')->post(route('extras.approve', $extra->id));
        $this->move($extra, 'silinme', '50', ['reason' => 'Sınıb', 'place' => 'stock', 'sure' => 1])->assertSessionHasNoErrors();
        $this->pay('1000', $gone);
        DB::table('estimate_lines')->where('id', $gone->id)->update(['removed_in' => 2]);
        $sums = new Sums([$this->project->id]);
        $rows = new PlanFact(Project::with(['sites', 'estimates'])->find($this->project->id), $sums);
        $this->assertSame(['6000.00', ['1000.00'], ['outside' => '500.00', 'people' => '1500.00', 'other' => '1000.00']], [(string) $rows->total()->fact, array_map(strval(...), array_column($rows->removed(), 'fact')), array_map(strval(...), $rows->below())]);
        $this->assertSame(['10000.00', '10000.00'], [(string) (new ProjectMoney($this->project))->cost(), (string) (new Costs([$this->project->id], $sums))->total()]);
        $page = $this->switchTo('director')->get(route('summary.plan', ['layihe' => $this->project->id]))->assertOk();
        $this->assertStringContainsString('Smetadan çıxarılmış mövqelər 1 000,00', $this->said($page));
        $this->assertSame(1, preg_match('/href="([^"]+movqe=cixarilan[^"]*)"/', $page->getContent(), $found));
        $page = $this->said($this->get(html_entity_decode($found[1]))->assertOk());
        $this->assertStringContainsString('Yalnız smetadan çıxarılmış mövqelər', $page);
        $this->assertStringContainsString('Cəmi, AZN 1 000,00', $page);
        $this->expected('20000');
    }

    public function test_whatever_happens_panel_and_paper_say_the_same(): void
    {
        mt_srand((int) (getenv('SEED') ?: 22));
        $lines = $extras = [];
        for ($n = 1; $n <= 9; $n++) {
            $kind = ['both', 'both', 'material', 'work'][mt_rand(0, 3)];
            $lines[] = $this->line((string) $n, (string) mt_rand(5, 60), 'B0'.mt_rand(1, 2), ['name' => "Sətir {$n}", 'kind' => $kind, 'sale_price' => (string) mt_rand(10, 40), 'purchase_price' => $kind === 'work' || mt_rand(0, 5) === 0 ? null : mt_rand(300, 1500) / 100, 'labor_price' => $kind === 'material' ? '0' : (mt_rand(0, 6) === 0 ? null : mt_rand(100, 900) / 100)]);
        }
        $more = $this->goesOn($lines[0], '12', '30');
        $lines[] = $more;
        foreach ([null, $lines[1]->id, $lines[2]->id] as $n => $parent) {
            $extras[] = $one = ExtraMaterial::create(['project_id' => $this->project->id, 'site_id' => $lines[$n]->site_id, 'name' => "Kənar {$n}", 'unit' => 'm²', 'reason' => 'Lazımdır', 'parent_line_id' => $parent, 'user_id' => $this->people['pricer']->id]);
            DB::table('extra_materials')->where('id', $one->id)->update(['approved_by' => $this->people['director']->id, 'approved_at' => now()]);
        }
        DB::table('extra_materials')->where('id', $extras[2]->id)->update(['line_id' => $lines[4]->id]);
        $this->signed('9000');
        $deals = [];
        $machine = $this->machine()->id;
        for ($step = 0; $step < 50; $step++) {
            $line = $lines[mt_rand(0, 9)];
            $item = mt_rand(0, 3) === 0 ? $extras[mt_rand(0, 2)]->refresh() : $line;
            $some = (string) mt_rand(1, 15);
            switch (mt_rand(0, 13)) {
                case 0: case 1:
                    if (! $item instanceof EstimateLine || $item->kind !== 'work') {
                        $this->bring($item, $some, mt_rand(0, 4) === 0 ? null : (string) mt_rand(3, 14), mt_rand(0, 6) === 0 ? 'customer' : 'company');
                        if (mt_rand(0, 1)) {
                            $this->move($item, 'ver', (string) max(1, intdiv((int) $some, 2)));
                        }
                    }
                    break;
                case 2:
                    if ($item instanceof EstimateLine && $this->stock($item)->onHand()->isGreaterThan($some)) {
                        $this->useOnSite($item, $some);
                    }
                    break;
                case 3:
                    if ($line->kind !== 'material') {
                        $this->done($line, $some, mt_rand(0, 3) ? null : DB::table('daily_reports')->whereNotIn('id', DB::table('daily_reports')->whereNotNull('corrects_id')->select('corrects_id'))->value('id'));
                    }
                    break;
                case 4:
                    $this->pay((string) mt_rand(10, 90), mt_rand(0, 2) ? $line : null, ['İş haqqı', 'Nəqliyyat', 'İcarə'][mt_rand(0, 2)]);
                    break;
                case 5:
                    if ($line->kind !== 'material' && ! isset($deals[$line->id])) {
                        $deals[$line->id] = Deal::create(['project_id' => $this->project->id, 'performer_id' => $this->performer("Usta {$step}")->id, 'kind' => mt_rand(0, 1) ? 'volume' : 'fixed', 'title' => 'İş', 'estimate_line_id' => $line->id, 'unit' => 'm²', 'starts_on' => today()->subDays(30), 'user_id' => $this->people['director']->id]);
                        DB::table('deal_rates')->insert(['deal_id' => $deals[$line->id]->id, 'starts_on' => today()->subDays(30), 'price' => (string) mt_rand(3, 60), 'user_id' => $this->people['director']->id]);
                    }
                    break;
                case 6:
                    if ($deals) {
                        $deal = $deals[array_rand($deals)];
                        if ($deal->kind === 'volume' || ! DB::table('accruals')->where('deal_id', $deal->id)->exists()) {
                            if ($deal->kind === 'fixed') {
                                $this->accrue($deal, who: 'director');
                            } else {
                                DB::table('accruals')->insert(['project_id' => $this->project->id, 'deal_id' => $deal->id, 'from_on' => today(), 'to_on' => today(), 'posted_on' => today(), 'quantity' => $some, 'price' => '3', 'amount' => $some * 3, 'status' => 'confirmed', 'user_id' => $this->people['manager']->id, 'form_key' => $this->key()]);
                            }
                        }
                    }
                    break;
                case 7:
                    if ($line->kind !== 'work') {
                        $this->invoice([[$line, $some, (string) mt_rand(3, 14)]], mt_rand(0, 1) ? ['delivery' => '7.77'] : ['discount' => '1.11']);
                    }
                    break;
                case 8:
                    DB::table('estimate_lines')->where('id', $lines[8]->id)->update(['removed_in' => $step % 2 ? 1 : null]);
                    break;
                case 9:
                    if ($from = ReceiptLine::whereNotNull('estimate_line_id')->orderBy('id')->get()->shuffle(mt_rand())->first()) {
                        $this->move(EstimateLine::find($from->estimate_line_id), 'techizatciya', $some, ['receipt_line_id' => $from->id, 'reason' => 'Keyfiyyətsizdir']);
                    }
                    break;
                case 10:
                    // A part of an invoice is installation: for how much of the line, and nobody may have said yet for how many manats.
                    $row = DB::table('invoice_lines')->join('invoices', 'invoices.id', '=', 'invoice_id')->where('status', 'posted')->whereNotIn('invoice_lines.id', InvoiceLineLabour::select('invoice_line_id'))->orderBy('invoice_lines.id')->get(['invoice_lines.*'])->shuffle(mt_rand())->first();
                    $row && InvoiceLineLabour::create(['invoice_line_id' => $row->id, 'estimate_line_id' => $lines[mt_rand(0, 9)]->id, 'quantity' => $row->quantity, 'amount' => [null, '0', (string) BigDecimal::of($row->quantity)->toScale(2)][mt_rand(0, 2)], 'user_id' => $this->people['finance']->id]);
                    break;
                case 11:
                    $deal = Deal::create(['project_id' => $this->project->id, 'performer_id' => $this->performer('Elçin Quliyev')->id, 'machine_id' => $machine, 'kind' => 'hour', 'unit' => 'saat', 'title' => 'Ekskavator', 'estimate_line_id' => mt_rand(0, 1) ? $line->id : null, 'starts_on' => today(), 'user_id' => $this->people['director']->id]);
                    DB::table('accruals')->insert(['project_id' => $this->project->id, 'deal_id' => $deal->id, 'from_on' => today(), 'to_on' => today(), 'posted_on' => today(), 'quantity' => $some, 'price' => '5', 'amount' => $some * 5, 'status' => 'confirmed', 'user_id' => $this->people['manager']->id, 'decided_by' => $this->people['manager']->id, 'decided_at' => now(), 'form_key' => $this->key()]);
                    break;
                case 12:
                    if ($one = Invoice::where('status', 'posted')->orderBy('id')->get()->shuffle(mt_rand())->first()) {
                        $this->switchTo('finance')->post(route('invoices.cancel', $one->id), ['reason' => 'Səhv sənəd']);
                    }
                    break;
                case 13:
                    $row = InvoiceLineLabour::orderBy('id')->get()->shuffle(mt_rand())->first();
                    foreach ($row ? array_filter($deals, fn (Deal $deal) => $deal->estimate_line_id === $row->estimate_line_id) : [] as $deal) {
                        MontageAnswer::firstOrCreate(['deal_id' => $deal->id, 'invoice_line_id' => $row->invoice_line_id], ['answer' => ['same', 'shared', 'other'][mt_rand(0, 2)], 'user_id' => $this->people['manager']->id]);
                    }
                    break;
            }
            $this->expected();
        }
        $this->project->update(['status' => 'handed']);
        $this->expected();
        $this->project->update(['status' => 'closed']);
        $this->expected();
    }
}
