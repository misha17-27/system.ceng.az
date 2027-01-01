<?php

namespace Tests\Feature;

use App\Models\Change;
use App\Models\EstimateLine;
use App\Models\Expense;
use App\Models\ImportDraft;
use App\Models\Invoice;
use App\Models\LogEntry;
use App\Models\MaterialRequest;
use App\Models\Project;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Support\Control\Panel;
use App\Support\Estimate\Totals;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\BuildsProject;
use Tests\ChecksChanges;
use Tests\TestCase;

/** After some years the lists are long: they come page by page, and the filters, the search and the sums still know everything that is not on the page. */
class LongListsTest extends TestCase
{
    use BuildsProject, ChecksChanges, RefreshDatabase;

    private EstimateLine $line;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:00');
        $this->buildProject();
        $this->line = $this->line('1', '1000', more: ['name' => 'Kərpic']);
    }

    /** A project that only finance and the director know. */
    private function hidden(): Project
    {
        $project = $this->makeProject('Gizli');
        $project->members()->attach($this->people['finance']->id);

        return $project;
    }

    /** @return list<string> which of these stand on the page, in the order in which they stand there */
    private function shown(string $url, string $pattern): array
    {
        preg_match_all($pattern, $this->get($url)->assertOk()->getContent(), $found);

        return $found[0];
    }

    /** K-1 is the newest: one more invoice for every day before today. */
    private function invoices(int $count): void
    {
        $first = $this->invoice([[$this->line, '10', '10']], ['number' => 'K-1', 'due_on' => '2026-12-30']);
        foreach (range(2, $count) as $number) {
            $copy = $first->replicate()->forceFill(['number' => "K-{$number}", 'dated_on' => today()->subDays($number), 'due_on' => today()->subDays($number)->addMonth(), 'form_key' => $this->key()]);
            $copy->save();
            $first->lines()->sole()->replicate()->forceFill(['invoice_id' => $copy->id, 'form_key' => $this->key()])->save();
        }
    }

    public function test_invoices(): void
    {
        $this->invoices(60);
        $this->invoice([[$this->line, '1', '1']], ['number' => 'K-99', 'dated_on' => '2025-01-01'], post: false);
        $this->invoice([[$this->line('1', '1000', project: $this->hidden()), '1', '1']], ['number' => 'K-98']);
        $paid = Invoice::where('number', 'K-55')->sole();
        $part = Invoice::where('number', 'K-54')->sole();
        $this->paid($this->account(), '140', ["{$paid->id}-{$this->project->id}" => '100', "{$part->id}-{$this->project->id}" => '40']);
        $numbers = fn (int $from, int $to) => array_map(fn (int $number) => "K-{$number}", range($from, $to));
        $list = fn (array $more = []) => $this->shown(route('invoices', $more), '/K-\d+/');

        // One's own draft stands above all, however old its date is.
        $this->switchTo('finance');
        $this->assertSame(['K-99', 'K-98', ...$numbers(1, 48)], $list());
        $this->assertSame($numbers(49, 60), $list(['sehife' => 2]));
        $this->get(route('invoices', ['hal' => 'borc', 'sehife' => 2]))->assertSee(route('invoices', ['hal' => 'borc', 'sehife' => 1]));
        // A draft is not a debt yet.
        $this->assertSame(['K-98', ...$numbers(1, 49)], $list(['hal' => 'borc']));
        $this->assertSame([...$numbers(50, 54), ...$numbers(56, 60)], $list(['hal' => 'borc', 'sehife' => 2]));
        // K-30 is to be paid today, K-31 was to be paid yesterday.
        $this->assertSame([...$numbers(31, 54), ...$numbers(56, 60)], $list(['hal' => 'gecikir']));
        $this->assertSame(['K-57'], $list(['q' => 'k-57 metal']));
        $this->assertSame([], $list(['q' => 'k-55', 'hal' => 'borc']));
        $this->assertSame(['K-54'], $list(['q' => 'k-54', 'hal' => 'borc']));
        $this->get(route('invoices', ['q' => 'k-54']))->assertSee('60,00')->assertSee('Vaxtı keçib');
        $this->assertSame(['K-99'], $list(['q' => 'k-99']));
        $this->assertCount(20, $this->shown(route('search', ['q' => 'invoys metal']), '/<strong[^>]*>İnvoys/u'));
        $this->get(route('search', ['q' => 'invoys metal']))->assertSee('Hamısı göstərilmir');

        // Somebody who has only this project neither sees the other invoice nor the draft of finance.
        $this->switchTo('manager');
        $this->assertSame($numbers(1, 50), $list());
        $this->assertSame([], [...$list(['q' => 'k-98']), ...$list(['q' => 'k-99']), ...$list(['q' => 'gizli'])]);
        $this->get(route('suppliers.show', $this->supplier->id))->assertSee('K-50')->assertDontSee('K-51')->assertDontSee('K-98');
        $this->get(route('suppliers.show', [$this->supplier->id, 'invoys' => 2]))->assertSee('K-60')->assertDontSee('K-50<', false)
            ->assertSee(route('suppliers.show', [$this->supplier->id, 'invoys' => 1]).'#invoyslar');
    }

    public function test_an_address_behind_the_end_of_a_list_leads_to_its_beginning(): void
    {
        $this->invoices(3);
        $this->switchTo('finance')->get(route('invoices', ['q' => 'K-', 'sehife' => 2]))->assertRedirect(route('invoices', ['q' => 'K-']));
        $this->followingRedirects()->get(route('invoices', ['q' => 'K-', 'sehife' => 9]))->assertOk()->assertSee('K-3');
        // Another list of the same page stays where it was.
        $this->switchTo('director')->get(route('stock.item', [$this->project->id, $this->line->id, 'sehife' => 4, 'basqa' => 1]))->assertRedirect(route('stock.item', [$this->project->id, $this->line->id, 'basqa' => 1]));
        // There is nothing at all yet: that is what the page says.
        $this->get(route('transfers', $this->project->id))->assertOk();
    }

    public function test_expenses(): void
    {
        $first = $this->spend('100', ['payee' => 'Usta 1']);
        foreach (range(2, 60) as $number) {
            $first->replicate()->forceFill(['payee' => "Usta {$number}", 'spent_on' => today()->subDays($number), 'form_key' => $this->key()])->save();
        }
        $this->spend('5', ['payee' => 'Usta 90', 'project_id' => $this->hidden()->id]);
        $bank = $this->account();
        foreach (['Usta 58' => '100', 'Usta 59' => '30'] as $payee => $amount) {
            $this->post(route('expenses.pay', Expense::where('payee', $payee)->value('id')), ['account_id' => $bank->id, 'amount' => $amount, 'happened_on' => '2026-12-23', 'form_key' => $this->key()])->assertSessionHasNoErrors();
        }
        Expense::where('payee', 'Usta 57')->update(['cancelled_at' => now()]);
        $list = fn (array $more = []) => $this->shown(route('expenses', $more), '/Usta \d+/');
        $names = fn (int $from, int $to) => array_map(fn (int $number) => "Usta {$number}", range($from, $to));

        $this->switchTo('manager');
        $this->assertSame($names(1, 50), $list());
        $this->assertSame($names(51, 60), $list(['sehife' => 2]));
        $this->assertSame([...$names(51, 56), 'Usta 59', 'Usta 60'], $list(['hal' => 'borc', 'sehife' => 2]));
        $this->get(route('expenses', ['hal' => 'borc', 'sehife' => 2]))->assertSee(route('expenses', ['hal' => 'borc', 'sehife' => 1]));
        $this->assertSame(['Usta 59'], $list(['q' => 'usta 59 məktəb', 'hal' => 'borc']));
        $this->assertSame([], $list(['q' => 'usta 58', 'hal' => 'borc']));
        $this->assertSame([], $list(['q' => 'usta 90']));
        $this->assertSame(['Usta 58'], $list(['q' => 'usta 58']));
        $this->switchTo('finance')->get(route('expenses', ['q' => 'usta 59']))->assertSee('70,00');
    }

    public function test_suppliers(): void
    {
        foreach (range(11, 70) as $number) {
            $last = Supplier::create(['name' => "T-{$number}", 'categories' => $number > 68 ? 'Şifer' : 'Beton']);
        }
        $this->invoice([[$this->line, '10', '10']], ['supplier_id' => $last->id]);
        $names = fn (int $from, int $to) => array_map(fn (int $number) => "T-{$number}", range($from, $to));
        $list = fn (string $route, array $more = []) => $this->shown(route($route, $more), '/T-\d+/');

        // One more supplier, known to every test, stands before them.
        $this->switchTo('director');
        $this->assertSame($names(11, 59), $list('suppliers'));
        $this->assertSame($names(60, 70), $list('suppliers', ['sehife' => 2]));
        $this->assertSame(['T-69', 'T-70'], $list('suppliers', ['q' => 'sifer']));
        // The one who is owed something comes first, although by the name it would be on the second page.
        $this->assertSame(['T-70', ...$names(11, 58)], $list('payments.create'));
        $this->assertSame($names(59, 69), $list('payments.create', ['sehife' => 2]));
        $this->assertSame(['T-65'], $list('payments.create', ['q' => 't-65']));
        $this->get(route('suppliers', ['q' => 'sifer', 'sehife' => 3]))->assertRedirect(route('suppliers', ['q' => 'sifer']));
        // An old address, and the list has become shorter since: the last page that is left.
        $this->assertSame($names(59, 69), $list('payments.create', ['sehife' => 3]));
    }

    public function test_projects(): void
    {
        foreach (range(11, 60) as $number) {
            $this->makeProject("Obyekt {$number}");
        }
        $this->switchTo('director');
        $this->assertSame(array_map(fn (int $number) => "Obyekt {$number}", range(60, 11)), $this->shown(route('home'), '/Obyekt \d+|Məktəb/u'));
        $this->assertSame(['Məktəb'], $this->shown(route('home', ['sehife' => 2]), '/Obyekt \d+|Məktəb/u'));
        // The last page may lose its only project while somebody looks at it. The others are still there.
        $this->get(route('home', ['sehife' => 3]))->assertRedirect(route('home'));
    }

    public function test_the_journal(): void
    {
        foreach (range(10, 69) as $number) {
            LogEntry::create(['text' => "Qeyd {$number}"]);
        }
        $this->switchTo('director');
        $this->assertSame(array_map(fn (int $number) => "Qeyd {$number}", range(69, 20)), $this->shown(route('journal'), '/Qeyd \d+/'));
        $this->assertSame(array_map(fn (int $number) => "Qeyd {$number}", range(19, 10)), $this->shown(route('journal', ['sehife' => 2]), '/Qeyd \d+/'));
    }

    public function test_the_movements_of_a_material(): void
    {
        $this->bring($this->line, '100');
        $this->move($this->line, 'ver', '1');
        $moved = StockMovement::where('kind', 'issue')->sole();
        foreach (range(2, 60) as $number) {
            $moved->replicate()->forceFill(['happened_on' => today()->subDays($number), 'taken_by' => "Usta {$number}", 'form_key' => $this->key()])->save();
        }
        $url = fn (array $more = []) => route('stock.item', [$this->project->id, $this->line->id, ...$more]);
        $this->switchTo('storekeeper');
        $this->assertSame(array_map(fn (int $number) => "Usta {$number}", range(2, 49)), $this->shown($url(), '/Usta \d+/'));
        $this->assertSame(array_map(fn (int $number) => "Usta {$number}", range(50, 60)), $this->shown($url(['sehife' => 2]), '/Usta \d+/'));
        // What is there is counted from all of them.
        $this->get($url(['sehife' => 2]))->assertSee('40 m²')->assertSee('60 m²');
    }

    public function test_the_panel_shows_ten_projects_at_a_time(): void
    {
        foreach (range(2, 12) as $number) {
            $this->line('1', (string) $number, more: ['sale_price' => '100'], project: $this->makeProject("Obyekt {$number}"));
        }
        $this->switchTo('director');
        $names = fn (array $more = []) => $this->get(route('panel', $more))->assertOk()->viewData('panels')->getCollection()->map(fn (Panel $panel) => $panel->project->name)->all();
        $this->assertSame(array_map(fn (int $number) => "Obyekt {$number}", range(12, 3)), $names());
        $this->assertSame(['Obyekt 2', 'Məktəb'], $names(['sehife' => 2]));
        $this->get(route('panel'))->assertSee('Növbəti səhifə')->assertSee("1\u{00A0}200,00");
        Project::where('name', 'like', 'Obyekt 1%')->update(['status' => 'closed']);
        $this->assertSame(['Obyekt 12', 'Obyekt 11', 'Obyekt 10'], $names(['hal' => 'bagli']));
        $this->assertCount(9, $names());
        // Somebody comes back to a page that has no project any more.
        $this->get(route('panel', ['sehife' => 2]))->assertRedirect(route('panel'));
        Project::query()->update(['status' => 'closed']);
        $this->get(route('panel', ['hal' => 'bagli']))->assertSee(route('panel', ['hal' => 'bagli', 'sehife' => 2]));
    }

    public function test_the_stock_shows_two_hundred_materials_at_a_time_and_adds_up_all_of_them(): void
    {
        $receipt = $this->bring($this->line, '10', '2');
        [$line, $moved] = [$receipt->lines()->sole(), StockMovement::where('estimate_line_id', $this->line->id)->sole()];
        foreach (range(2, 203) as $number) {
            $item = $this->line((string) $number, '100', more: ['name' => "Boru {$number}"]);
            $copy = $line->replicate()->forceFill(['estimate_line_id' => $item->id, 'form_key' => $this->key()]);
            $copy->save();
            $moved->replicate()->forceFill(['estimate_line_id' => $item->id, 'receipt_line_id' => $copy->id, ...($moved->form_key ? ['form_key' => $this->key()] : [])])->save();
        }
        $codes = fn (array $more = []) => $this->get(route('stock', [$this->project->id, ...$more]))->assertOk()->viewData('items')->getCollection()->map->code()->values()->all();
        $this->switchTo('director');
        $this->assertCount(200, $codes());
        $this->assertSame(['B01-201', 'B01-202', 'B01-203'], $codes(['siyahi' => 2]));
        $this->assertSame(['B01-203'], $codes(['q' => 'boru 203']));
        // 203 materials, 10 of each, 2 manats each.
        foreach ([1, 2] as $page) {
            $this->get(route('stock', [$this->project->id, 'siyahi' => $page]))->assertSee("4\u{00A0}060,00 AZN");
        }
        // One that a new version took out may stand in the same place as the one that came instead of it, and somebody works on them while another person leafs.
        EstimateLine::whereIn('seq', ['200', '201'])->update(['position' => 200]);
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('analyze');
        }
        $first = $codes();
        EstimateLine::where('seq', substr(end($first), 4))->update(['note' => 'Baxıldı']);
        $this->assertCount(203, array_unique([...$first, ...$codes(['siyahi' => 2])]));
    }

    /** A page shows fifty lines, the sums above it are of all three thousand, and it asks the database as often as for sixty. */
    public function test_plan_and_fact_of_three_thousand_lines(): void
    {
        $row = collect($this->line->getAttributes())->except('id')->all();
        $add = function (int $from, int $until) use ($row): void {
            foreach (array_chunk(range($from, $until), 500) as $numbers) {
                DB::table('estimate_lines')->insert(array_map(fn (int $number) => [...$row, 'seq' => (string) $number, 'position' => $number, 'name' => "Sətir {$number}", 'quantity' => '10'], $numbers));
            }
        };
        $add(2, 60);
        $this->spend('30', ['category_id' => \App\Models\ExpenseCategory::whereNull('covers')->value('id')]);
        DB::table('expenses')->update(['estimate_line_id' => EstimateLine::where('seq', '60')->value('id')]);
        $asked = 0;
        DB::listen(function () use (&$asked): void {
            $asked++;
        });
        $this->switchTo('director');
        $page = function (int $number = 1) use (&$asked): array {
            $asked = 0;
            $html = $this->get(route('summary.plan', ['layihe' => $this->project->id, 'sehife' => $number]))->assertOk()->getContent();
            preg_match_all('/<span class="code">(B01-\d+)<\/span>/', $html, $codes);

            return [$codes[1], $asked, $html];
        };
        $page();
        [$codes, $before] = $page();
        $this->assertCount(50, $codes);
        $add(61, 3000);
        [$codes, $now, $html] = $page();
        $this->assertSame(['B01-001', 'B01-050', $before], [$codes[0], end($codes), $now]);
        // The one line that has cost something stands on another page, and the sum is here.
        $this->assertStringContainsString('Faktiki maya dəyəri 30,00', $this->said($html));
        $this->assertSame(['B01-2951', 'B01-3000'], [$page(60)[0][0], $page(60)[0][49]]);
        $this->get(route('summary.print', ['plan-fakt', 'layihe' => $this->project->id]))->assertOk()->assertSee('Çap üçün çox uzundur');
    }

    public function test_the_search_finds_old_requests(): void
    {
        $asked = $this->ask($this->line, '1');
        [$first, $pipe] = [$asked->request, $this->line('2', '100', more: ['name' => 'Boru'])];
        foreach (range(2, 25) as $number) {
            $copy = $first->replicate()->forceFill(['number' => $number]);
            $copy->save();
            $asked->replicate()->forceFill(['request_id' => $copy->id, 'form_key' => $this->key(), 'estimate_line_id' => $number === 2 ? $pipe->id : $this->line->id])->save();
        }
        $numbers = fn (string $text) => $this->shown(route('search', ['q' => $text]), '/(?<=Material sifarişi № )\d+/u');
        $this->switchTo('buyer');
        $this->assertSame(array_map(strval(...), [...range(25, 6)]), $numbers('kərpic'));
        $this->get(route('search', ['q' => 'kerpic']))->assertSee('Hamısı göstərilmir');
        $this->assertSame(['2'], $numbers('boru'));
        $this->assertSame(['2'], $numbers('məktəb boru foreman'));
        $this->get(route('search', ['q' => 'sifarişi № 3']))->assertRedirect(route('requests.show', MaterialRequest::where('number', 3)->sole()->id));
        MaterialRequest::where('number', 2)->sole()->lines()->update(['status' => 'cancelled']);
        $this->assertSame([], $numbers('boru'));
    }

    /** The customer has written the estimate anew: of 2 000 lines the half has another volume and the other half is gone, and 1 000 are new. It is one request, and it goes the way of any other. */
    public function test_a_change_of_three_thousand_lines(): void
    {
        $this->people['estimator']->forceFill(['can_view_costs' => true])->save();
        $estimate = $this->line->estimate;
        $this->line->delete();
        $about = ['section' => 'Dam işləri', 'kind' => 'both', 'unit' => 'm²', 'sale_price' => '22', 'purchase_price' => '12', 'labor_price' => '5'];
        foreach (array_chunk(range(1, 2000), 200) as $some) {
            EstimateLine::insert(array_map(fn (int $number) => [...$about, 'estimate_id' => $estimate->id, 'site_id' => $this->line->site_id, 'position' => $number, 'seq' => (string) $number, 'name' => "İş {$number}", 'quantity' => '100'], $some));
        }
        $this->signed(['amount' => '4400000']);
        $this->mayAgree('customer');
        $row = fn (int $number, string $quantity, array $says = []) => ['seq' => (string) $number, 'site' => 'B01', 'name' => "İş {$number}", 'spec' => '', 'note' => '', 'quantity' => $quantity, ...$about, ...$says];
        $file = [...array_map(fn (int $number) => $row($number, '140'), range(1, 1000)), ...array_map(fn (int $number) => $row($number, '10', ['name' => "Yeni {$number}", 'sale_price' => '8', 'purchase_price' => null]), range(2001, 3000))];
        ImportDraft::create(['project_id' => $this->project->id, 'estimate_id' => $estimate->id, 'user_id' => $this->people['estimator']->id, 'filename' => 'smeta.xlsx', 'file' => 'drafts/1.xlsx', 'data' => ['info' => ['number' => 'S-1', 'dated_on' => '', 'vat' => ''], 'errors' => [], 'new_sites' => [], 'rows' => $file]]);

        // 1 000 × 40 × 22 more, 1 000 × 100 × 22 less and 1 000 × 10 × 8 for what is new
        $url = route('estimates.compare', $estimate->id);
        $page = $this->said($this->switchTo('estimator')->get($url)->assertOk());
        $this->assertStringContainsString('Dəyişən 1000 Yeni nömrə 0 Yeni 1000 Çıxarılan 1000 Dəyişmir 0 Müqavilənin məbləği, indi 4 400 000,00 AZN Dəyişiklik təsdiqlənsə 3 160 000,00 AZN Fərq -1 240 000,00 AZN', $page);
        $this->post($url, ['action' => 'change', 'version' => $this->versionOf($url), 'form_key' => $this->key(), 'what' => 'Sifarişçi yeni smeta göndərib', 'asked_by' => 'letter'])->assertSessionHasNoErrors()->assertSessionHas('success');
        $change = Change::sole();
        $this->assertSame(['add' => 1000, 'remove' => 1000, 'volume' => 1000], $change->lines()->pluck('what')->countBy()->sortKeys()->all());

        // The page has fifty of them, and its sums are of all.
        $shows = function (string $who, int $number) use ($change): array {
            $page = $this->switchTo($who)->get(route('changes.show', [$change->id, 'sehife' => $number]))->assertOk()->getContent();
            preg_match_all('~<td class="what"><strong>((?:İş|Yeni) \d+)</strong>~u', $page, $names);

            return [count($names[1]), $names[1][0], end($names[1]), str_contains($this->said($page), '-1 240 000,00 AZN'), str_contains($page, 'Növbəti səhifə')];
        };
        $this->assertSame([[50, 'İş 1', 'İş 50', true, true], [50, 'İş 1001', 'İş 1050', true, true], [50, 'Yeni 2951', 'Yeni 3000', true, false], [50, 'İş 1', 'İş 50', false, true]], [$shows('estimator', 1), $shows('manager', 21), $shows('finance', 60), $shows('foreman', 1)]);
        // 1 000 × 40 × 17 more and 1 000 × 100 × 17 less. What the new ones cost is not known.
        $this->assertStringContainsString('Plan maya dəyəri Natamam: 1000 mövqenin alış və ya işçilik qiyməti məlum deyil 3 400 000,00 AZN 2 380 000,00 AZN -1 020 000,00 AZN', $this->said($this->switchTo('director')->get(route('changes.show', $change->id))));

        $this->assertSame(3000, count($this->changeSent($this->changeForwarded($change))->lines));
        $this->changeAnswered($change->answers()->sole());
        $this->assertSame([2000, '4400000.00'], [$estimate->lines()->count(), (string) $this->project->refresh()->contract->sum()]);
        $this->pressApprove($change)->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame([2000, 1000, '3160000.00', 2], [$estimate->lines()->count(), $estimate->removedLines()->count(), (string) $this->project->refresh()->contract->sum(), $estimate->refresh()->version]);
        $this->assertSame([azn('3160000'), azn('2380000'), 1000], [azn(($total = Totals::of($this->project))->sale), azn($total->cost), $total->incomplete]);
        $this->assertSame([50, 'Yeni 2951', 'Yeni 3000', true, false], $shows('director', 60));
        $this->assertStringContainsString('2000 mövqe', $this->said($this->get(route('estimates.version', [$estimate->id, 1]))->assertOk()->assertSee(azn('4400000'))));
    }
}
