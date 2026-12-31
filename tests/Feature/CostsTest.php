<?php

namespace Tests\Feature;

use App\Models\DailyReport;
use App\Models\Deal;
use App\Models\EstimateLine;
use App\Models\ExpenseCategory;
use App\Models\ExtraMaterial;
use App\Models\Invoice;
use App\Models\MontageAnswer;
use App\Support\Exact;
use App\Support\Labour\Accruing;
use App\Support\Money\Debts;
use App\Support\Money\ProjectMoney;
use App\Support\Money\Sums;
use App\Support\Role;
use App\Support\Summary\Costs;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\BuildsProject;
use Tests\TestCase;

/** "Bütün xərclər", with the numbers of the check of step 22: every manat once, on its day and in its building, and whatever leads there names the same sum. */
class CostsTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:00');
        $this->buildProject();
    }

    /** @return array<string, string> the sums by kind */
    private function kinds(?string $from = null, ?string $until = null, ?string $site = null): array
    {
        $costs = new Costs([$this->project->id], new Sums([$this->project->id]), $from, $until, site: $site === null ? null : $this->project->sites()->firstWhere('code', $site));

        return array_map(fn (object $kind) => (string) $kind->amount, $costs->kinds());
    }

    private function accrual(Deal $deal, string $amount, string $day): void
    {
        DB::table('accruals')->insert(['project_id' => $deal->project_id, 'deal_id' => $deal->id, 'from_on' => $day, 'to_on' => $day, 'posted_on' => $day, 'quantity' => 1, 'price' => $amount, 'amount' => $amount, 'status' => 'confirmed', 'user_id' => $this->people['manager']->id, 'form_key' => $this->key()]);
    }

    private function packed(Invoice $invoice, EstimateLine $line, string $quantity, string $amount): void
    {
        DB::table('invoice_line_labours')->insert(['invoice_line_id' => $invoice->lines()->sole()->id, 'estimate_line_id' => $line->id, 'quantity' => $quantity, 'amount' => $amount, 'user_id' => $this->people['finance']->id]);
    }

    public function test_installation_that_a_master_has_been_paid_for_too(): void
    {
        $line = $this->line('1', '10', more: ['name' => 'Pəncərə', 'unit' => 'ədəd', 'purchase_price' => '60', 'labor_price' => '30', 'sale_price' => '120']);
        $this->receive($this->ordered($line, '10', '90'), '10');
        $this->packed($invoice = $this->invoice([[$line, '10', '90']]), $line, '10', '300');
        $this->move($line, 'ver', '10')->assertSessionHasNoErrors();
        $this->useOnSite($line, '10');
        $deal = $this->deal('Elşən', 'volume', '30', $line);
        $this->accrual($deal, '300', '2026-12-20');
        $same = fn () => MontageAnswer::create(['deal_id' => $deal->id, 'invoice_line_id' => $invoice->lines()->sole()->id, 'answer' => 'same', 'user_id' => $this->people['manager']->id]);
        $same();
        $money = new ProjectMoney($this->project);
        $this->assertSame(['900.00', '900.00'], [(string) $money->cost(), (string) $money->debt]);
        $this->assertSame(['material' => '600.00', 'montaj' => '300.00'], array_filter($this->kinds(), fn (string $sum) => $sum !== '0.00'));
        // 200 more for something that was not in the package: the kind and its documents say the same, however often they are asked.
        $this->accrual($deal, '200', '2026-12-21');
        $costs = new Costs([$this->project->id], $sums = new Sums([$this->project->id]));
        $rows = fn (Costs $costs) => (string) Debts::sum(DB::query()->fromSub($costs->documents('is'), 'rows')->get([Exact::shown('coins', 2, 'amount')])->map(fn (object $row) => decimal($row->amount)))->toScale(2);
        $this->assertSame(['200.00', '200.00', '200.00'], [(string) $costs->kinds()['is']->amount, $rows($costs), $rows(new Costs([$this->project->id], $sums))]);
        $this->assertSame('1100.00', (string) (new ProjectMoney($this->project))->cost());
    }

    /** 500 are on his paper, and 300 of them stand in the invoice already: the row says why it is less. Until somebody has said that it is one work, both are counted, and the list says that. */
    public function test_a_row_that_is_less_than_its_paper_says_why(): void
    {
        $line = $this->line('1', '10', more: ['name' => 'Pəncərə', 'unit' => 'ədəd', 'purchase_price' => '60', 'labor_price' => '30', 'sale_price' => '120']);
        $this->packed($invoice = $this->invoice([[$line, '10', '90']]), $line, '10', '300');
        $this->accrual($deal = $this->deal('Elşən', 'volume', '30', $line), '500', '2026-12-20');
        $page = fn (array $more = [], string $who = 'director') => $this->said($this->switchTo($who)->get(route('summary.costs', ['layihe' => $this->project->id, 'dovr' => 'butun', ...$more]))->assertOk());
        $this->assertStringContainsString('Təkrar ola bilər: 300,00 AZN.', $page());
        // Whoever is asked gets there from here. Finance reads it and is not asked, and neither is anybody about a project that is closed.
        $asks = fn (string $who, array $chosen = []) => str_contains($this->switchTo($who)->get(route('summary.costs', ['dovr' => 'butun', ...$chosen]))->assertOk()->getContent(), e(route('deals', $this->project->id).'#ne-etmeli').'">“Eyni işdir?” sualına cavab ver');
        $one = ['layihe' => $this->project->id];
        $this->people['finance']->forceFill(['can_view_costs' => true])->save();
        $this->assertSame([true, false, false], [$asks('director', $one), $asks('director', [...$one, 'nov' => 'is']), $asks('finance', $one)]);
        DB::table('projects')->update(['status' => 'closed']);
        $this->assertFalse($asks('director', $one));
        DB::table('projects')->update(['status' => 'active']);
        // Not of a part of the cost, and not to somebody who may not know what masters earn.
        $this->project->members()->attach($this->people['tick'] = $this->person('storekeeper-plus', [Role::Storekeeper], costs: true));
        foreach ([$page(['nov' => 'is']), $page(['yazan' => $this->people['manager']->id]), $page(who: 'tick')] as $said) {
            $this->assertStringNotContainsString('Təkrar', $said);
        }
        $this->assertStringNotContainsString('invoysdadır', $page(['nov' => 'is']));
        MontageAnswer::create(['deal_id' => $deal->id, 'invoice_line_id' => $invoice->lines()->sole()->id, 'answer' => 'same', 'user_id' => $this->people['manager']->id]);
        $this->assertStringNotContainsString('Təkrar', $page());
        $this->assertStringContainsString('200,00 invoysdadır: 300,00', $page(['nov' => 'is']));
        $this->assertStringContainsString('200,00 invoysdadır: 300,00', $this->said($this->get(route('summary.print', ['xercler', 'layihe' => $this->project->id, 'dovr' => 'butun']))->assertOk()));
    }

    public function test_the_customers_own_material_with_installation(): void
    {
        $line = $this->line('1', '10', more: ['name' => 'Qapı', 'unit' => 'ədəd', 'purchase_price' => '50', 'labor_price' => '4', 'sale_price' => '60']);
        $this->bring($line, '10', source: 'customer');
        $this->move($line, 'ver', '10', ['owner' => 'customer'])->assertSessionHasNoErrors();
        $this->useOnSite($line, '10', 'customer');
        $this->assertSame([], $this->kinds());
        $this->packed($this->invoice([[$line, '10', '4']]), $line, '10', '40');
        $this->assertSame(['montaj' => '40.00'], $this->kinds());
        $money = new ProjectMoney($this->project);
        $this->assertSame(['40.00', '40.00'], [(string) $money->cost(), (string) $money->debt]);
    }

    public function test_general_material_in_two_buildings(): void
    {
        [$one, $two] = [$this->line('1', '10'), $this->line('1', '10', 'B02')];
        $concrete = $this->line('5', '1000', 'UM', ['name' => 'Beton', 'unit' => 'm³', 'kind' => 'material', 'labor_price' => null]);
        $this->bring($concrete, '90', '80');
        $this->move($concrete, 'ver', '90')->assertSessionHasNoErrors();
        foreach (['B01' => '60', 'B02' => '30'] as $site => $quantity) {
            $report = $this->report('foreman', $site, ['idle_reason' => 'Yağış']);
            $this->fill($report, [], [[$concrete, $quantity]]);
            $this->post(route('reports.send', $report->id))->assertSessionHasNoErrors();
            $this->approve($report)->assertSessionHasNoErrors();
        }
        $this->assertSame([['material' => '4800.00'], ['material' => '2400.00'], ['material' => '7200.00']], [$this->kinds(site: 'B01'), $this->kinds(site: 'B02'), $this->kinds()]);
        // What nobody can put into a building is named, and only that of the kind which is open.
        $this->spend('70', ['category_id' => ExpenseCategory::where('name', 'Nəqliyyat')->value('id')]);
        $this->accrual($this->deal('Elşən', 'fixed', '500', null, ['title' => 'Qarovul']), '500', '2026-12-20');
        $page = fn (array $more = []) => $this->said($this->switchTo('director')->get(route('summary.costs', ['layihe' => $this->project->id, 'dovr' => 'butun', 'bina' => 'B01', ...$more]))->assertOk());
        $this->assertStringContainsString('Cəmi, AZN 4 800,00', $said = $page());
        $this->assertStringContainsString('Binası bilinməyən xərclər bura daxil deyil: 570,00 AZN.', $said);
        $this->assertStringNotContainsString('Binası bilinməyən', $page(['nov' => 'material']));
        $costs = new Costs([$this->project->id], new Sums([$this->project->id]), site: $this->project->sites()->firstWhere('code', 'B01'));
        // Whoever reads the rows after the sums does not count it twice.
        [$costs->beside(), $costs->montage(), $costs->kinds()];
        $this->assertSame(['570.00', '500.00', '0.00'], [(string) $costs->elsewhere(), (string) $costs->elsewhere('is'), (string) $costs->elsewhere('material')]);
    }

    public function test_a_report_that_was_corrected_later_changes_its_own_month(): void
    {
        $line = $this->line('1', '500', more: ['purchase_price' => '10', 'labor_price' => '8']);
        $this->bring($line, '100', '10');
        $this->move($line, 'ver', '100')->assertSessionHasNoErrors();
        $deal = $this->deal('Elşən', 'volume', '8', $line, ['starts_on' => '2026-12-01']);
        // The pages of step 18 will do it with the approval.
        $accrued = fn (DailyReport $report, ?DailyReport $before) => DB::table('accruals')->where('report_id', $report->id)->exists() || Accruing::ofReport($report->refresh(), $before?->refresh(), $this->people['manager']);
        $report = $this->report(more: ['work_date' => '2026-12-21']);
        $this->fill($report, [[$line, '60']], [[$line, '60']]);
        $this->workedBy($report, [$deal->id => '40']);
        $this->post(route('reports.send', $report->id))->assertSessionHasNoErrors();
        $this->approve($report)->assertSessionHasNoErrors();
        $accrued($report, null);
        [$december, $january] = [['2026-12-01', '2026-12-31'], ['2027-01-01', '2027-01-31']];
        $this->assertSame([['material' => '600.00', 'is' => '320.00'], []], [$this->kinds(...$december), $this->kinds(...$january)]);
        $this->travelTo(Carbon::parse('2027-01-11 10:00'));
        $this->switchTo('foreman')->post(route('reports.correct', $report->id), ['reason' => 'Səhv ölçülüb'])->assertSessionHasNoErrors();
        $new = DailyReport::where('corrects_id', $report->id)->sole();
        $this->fill($new, [[$line, '50']], [[$line, '50']]);
        $this->workedBy($new, [$deal->id => '30']);
        $this->post(route('reports.send', $new->id))->assertSessionHasNoErrors();
        $this->approve($new)->assertSessionHasNoErrors();
        $accrued($new, $report);
        $this->assertSame([['material' => '500.00', 'is' => '240.00'], []], [$this->kinds(...$december), $this->kinds(...$january)]);
    }

    /** Whoever types the words into both reports finds the same lines with all that belongs to them, and also what no estimate has any more. */
    /** One day alone, and one master alone: what he has cost is what his own account says he has earned. */
    public function test_one_day_and_one_master(): void
    {
        [$his, $other] = [$this->deal('Elşən', 'fixed', '500', null, ['title' => 'Qarovul']), $this->deal('Rauf', 'fixed', '500', null, ['title' => 'Təmizlik'])];
        foreach ([[$his, '100', '2026-12-10'], [$his, '50', '2026-12-11'], [$other, '7', '2026-12-11'], [$his, '30', '2026-12-12']] as [$deal, $sum, $day]) {
            $this->accrual($deal, $sum, $day);
        }
        DB::table('accruals')->update(['decided_at' => now()]);
        $this->assertSame([['is' => '57.00'], ['is' => '187.00'], []], [$this->kinds('2026-12-11', '2026-12-11'), $this->kinds(), $this->kinds('2026-12-13', '2026-12-13')]);
        $page = fn (string $report, array $of) => $this->said($this->switchTo('director')->get(route("summary.{$report}", ['layihe' => $this->project->id, ...$of]))->assertOk());
        $this->assertStringContainsString('Cəmi, AZN 57,00', $page('costs', ['bas' => '2026-12-11', 'son' => '2026-12-11']));
        $this->assertStringContainsString('Cəmi, AZN 50,00', $page('costs', ['bas' => '2026-12-11', 'son' => '2026-12-11', 'usta' => $his->performer_id]));
        $this->assertStringContainsString('Cəmi, AZN 180,00', $page('costs', ['dovr' => 'butun', 'usta' => $his->performer_id]));
        $this->assertStringContainsString('Borc, AZN 180,00', $page('statement', ['dovr' => 'butun', 'kim' => "u{$his->performer_id}"]));
    }

    public function test_words_find_a_line_with_all_that_belongs_to_it(): void
    {
        [$wall, $gone] = [$this->line('14', '100', more: ['name' => 'Divar', 'kind' => 'both']), $this->line('2', '10', more: ['name' => 'Köhnə qapı'])];
        $extra = fn (string $name, array $more) => ExtraMaterial::create(['project_id' => $this->project->id, 'site_id' => $wall->site_id, 'name' => $name, 'unit' => 'ədəd', 'reason' => 'Lazımdır', 'user_id' => $this->people['pricer']->id, ...$more]);
        foreach ([[$extra('Vint', ['parent_line_id' => $wall->id]), '5'], [$extra('Əvvəlki kərpic', ['line_id' => $wall->id]), '7'], [$extra('Skoç', []), '11']] as [$item, $price]) {
            $this->bring($item, '10', $price);
            $item->forceFill(['approved_at' => now()])->save();
            $this->move($item, 'silinme', '10', ['reason' => 'Sınıb', 'place' => 'stock', 'sure' => 1])->assertSessionHasNoErrors();
        }
        $category = ExpenseCategory::where('name', 'Nəqliyyat')->value('id');
        $this->spend('100', ['category_id' => $category])->forceFill(['estimate_line_id' => $wall->id])->save();
        $this->spend('1000', ['category_id' => $category])->forceFill(['estimate_line_id' => $gone->id])->save();
        DB::table('estimate_lines')->where('id', $gone->id)->update(['removed_in' => 2]);
        $sum = fn (string $words) => preg_match('/Cəmi, AZN ([\d ]+,\d\d)/u', $this->said($this->switchTo('director')->get(route('summary.costs', ['layihe' => $this->project->id, 'dovr' => 'butun', 'q' => $words]))->assertOk()), $found) ? $found[1] : null;
        // 100 of expenses, 50 of screws that are a detail of the wall, and 70 of what has become the wall.
        $this->assertSame(['220,00', '220,00', '1 000,00', '110,00', '50,00', null], [$sum('divar'), $sum('b01-014'), $sum('KÖHNƏ qapı'), $sum('skoc'), $sum('vint'), $sum('yoxdur')]);
        foreach (['divar', 'b01-014'] as $words) {
            $this->assertStringContainsString('Mövqelər üzrə faktiki 220,00', $this->said($this->get(route('summary.plan', ['layihe' => $this->project->id, 'q' => $words]))->assertOk()));
        }
    }

    public function test_words_do_not_ask_project_after_project(): void
    {
        $this->line('1', '100');
        $count = function (): int {
            // The first page after a project has appeared also looks for what it has to remind of.
            $this->switchTo('director')->get(route('home'));
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get(route('summary.costs', ['dovr' => 'butun', 'q' => 'dam']))->assertOk();

            return count(DB::getQueryLog());
        };
        $this->makeProject('İkinci');
        $few = $count();
        foreach (range(1, 6) as $n) {
            $this->makeProject("Obyekt {$n}");
        }
        $this->assertSame($few, $count());
    }

    /** Whatever somebody has chosen in another report, and every row below that belongs to no line. */
    public function test_every_figure_of_plan_and_fact_opens_the_same_sum(): void
    {
        [$roof, $gone] = [$this->line('1', '100'), $this->line('2', '10', more: ['name' => 'Köhnə qapı'])];
        $this->receive($this->ordered($roof, '100', '12'), '100');
        $this->invoice([[$roof, '100', '12']], ['delivery' => '30']);
        $this->move($roof, 'ver', '90')->assertSessionHasNoErrors();
        $this->move($roof, 'silinme', '10', ['reason' => 'Sınıb', 'place' => 'stock', 'sure' => 1])->assertSessionHasNoErrors();
        $this->useOnSite($roof, '60');
        $extra = ExtraMaterial::create(['project_id' => $this->project->id, 'site_id' => $roof->site_id, 'name' => 'Vint', 'unit' => 'ədəd', 'reason' => 'Lazımdır', 'user_id' => $this->people['pricer']->id]);
        $this->bring($extra, '10', '3');
        $extra->forceFill(['approved_at' => now()])->save();
        $this->move($extra, 'silinme', '4', ['reason' => 'Sınıb', 'place' => 'stock', 'sure' => 1])->assertSessionHasNoErrors();
        $this->move($extra, 'ver', '6')->assertSessionHasNoErrors();
        $this->useOnSite($extra, '6');
        $this->accrual($master = $this->deal('Elşən', 'fixed', '300', $roof), '300', '2026-12-20');
        $this->accrual($this->deal('Vaqif', 'fixed', '500', null, ['title' => 'Qarovul']), '500', '2026-12-20');
        $this->accrual($crane = $this->deal('Rüstəm', 'fixed', '90', null, ['title' => 'Kran']), '90', '2026-12-20');
        $crane->forceFill(['machine_id' => DB::table('machines')->insertGetId(['kind' => 'Kran', 'user_id' => $this->people['manager']->id])])->save();
        foreach (['Nəqliyyat' => ['70', null], 'Subpodrat' => ['41', null], 'Texnika' => ['23', null], 'İş haqqı' => ['17', $gone->id]] as $category => [$amount, $line]) {
            $this->spend($amount, ['category_id' => ExpenseCategory::where('name', $category)->value('id')])->forceFill(['estimate_line_id' => $line])->save();
        }
        DB::table('estimate_lines')->where('id', $gone->id)->update(['removed_in' => 2]);
        $this->switchTo('director');
        foreach ([[], ['nov' => 'itki'], ['usta' => (string) $master->performer_id], ['yazan' => (string) $this->people['foreman']->id], ['movqesiz' => '1'], ['bas' => '2026-12-22', 'son' => '2026-12-22']] as $chosen) {
            $page = $this->get(route('summary.plan', ['layihe' => $this->project->id, ...$chosen]))->assertOk()->getContent();
            preg_match_all('/<tr[^>]*>(.*?)<\/tr>/su', $page, $rows);
            $opened = [];
            foreach ($rows[1] as $row) {
                if (preg_match('/<a href="([^"]*yekun-hesabatlar\/xercler[^"]*)">\s*([\d\s\x{A0}]+,\d\d)/u', $row, $found)) {
                    $sum = trim(preg_replace('/[\s\x{A0}]+/u', ' ', $found[2]));
                    $opened[explode(' <', trim(preg_replace('/\s+/u', ' ', strip_tags($row))))[0]] = $sum;
                    $this->assertStringContainsString("Cəmi, AZN {$sum} ", $this->said($this->get(html_entity_decode($found[1]))->assertOk()).' ', json_encode($chosen).' '.$found[1]);
                }
            }
            $this->assertSame(['1 140,00', '30,00', '541,00', '113,00', '70,00', '30,00', '17,00'], array_values($opened), json_encode($chosen));
        }
        // What was opened is said, and there is a way back.
        $this->assertStringContainsString('Yalnız mövqesiz xərclər: Texnika', $this->said($this->get(route('summary.costs', ['layihe' => $this->project->id, 'dovr' => 'butun', 'movqesiz' => 'texnika']))->assertSee('Bütün növlər')));
    }
}
