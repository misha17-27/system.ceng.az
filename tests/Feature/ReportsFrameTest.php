<?php

namespace Tests\Feature;

use App\Http\Controllers\SummaryController;
use App\Models\Deal;
use App\Models\EstimateLine;
use App\Models\ExpenseCategory;
use App\Models\ExtraMaterial;
use App\Models\Invoice;
use App\Models\Project;
use App\Support\Role;
use App\Support\Summary\Table;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\BuildsProject;
use Tests\ChecksChanges;
use Tests\TestCase;

/** The four reports have one frame: what was chosen stands in the address, and the page, Excel and the paper have the same rows. */
class ReportsFrameTest extends TestCase
{
    use BuildsProject, ChecksChanges, RefreshDatabase;

    private const NAMES = ['plan-fakt' => 'plan', 'xercler' => 'costs', 'hesablasma' => 'statement', 'sifarisciler' => 'customers'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:00');
        $this->buildProject();
    }

    /** Costs of every kind in two buildings, and more expenses than one page has. */
    private function spendOnEverything(): void
    {
        [$roof, $wall] = [$this->line('1', '100'), $this->line('2', '50', 'B02', ['name' => 'Divar'])];
        $this->receive($this->ordered($roof, '100', '12'), '100');
        $this->receive($this->ordered($wall, '50', '7.3333'), '50');
        $this->move($roof, 'ver', '90')->assertSessionHasNoErrors();
        $this->move($wall, 'ver', '50')->assertSessionHasNoErrors();
        $this->move($roof, 'silinme', '10', ['reason' => 'Sınıb', 'place' => 'stock', 'sure' => 1])->assertSessionHasNoErrors();
        $this->approve($this->reported([[$roof, '60']], [[$roof, '60']], 20))->assertSessionHasNoErrors();
        $report = $this->report(site: 'B02');
        $this->fill($report, [[$wall, '33.3']], [[$wall, '33.3']]);
        $this->post(route('reports.send', $report->id))->assertSessionHasNoErrors();
        $this->approve($report)->assertSessionHasNoErrors();
        $this->invoice([[$roof, '100', '12']], ['delivery' => '200']);
        $this->accrue($this->deal('Elşən', 'fixed', '450', $roof), who: 'director');
        $category = ExpenseCategory::where('name', 'Nəqliyyat')->value('id') ?? ExpenseCategory::whereNull('covers')->value('id');
        foreach (range(1, 57) as $index) {
            $this->spend('1.'.sprintf('%02d', $index), ['category_id' => $category]);
        }
        DB::table('expenses')->where('id', '<=', 3)->update(['estimate_line_id' => $wall->id]);
        $this->income($account = $this->account(), '1000');
        $this->paid($account, '300');
    }

    /** @return array{list<array<string, string>>, list<string>} the numbers of every row by the name of their column, with the small words below them under "Qeyd", and what is called by the first one */
    private function numbers(string $html): array
    {
        $page = new DOMDocument;
        @$page->loadHTML('<?xml encoding="utf-8"?>'.$html);
        $find = new DOMXPath($page);
        $rows = $names = [];
        foreach ($find->query('//main//table/tbody/tr') as $row) {
            [$numbers, $said] = [[], []];
            foreach ($find->query('.//span[contains(concat(" ", @class, " "), " hint ")]', $row) as $hint) {
                if ($find->query('ancestor::td[contains(concat(" ", @class, " "), " n ")]', $hint)->length) {
                    $said[] = trim(preg_replace('/\s+/u', ' ', $hint->textContent));
                }
                $hint->parentNode->removeChild($hint);
            }
            foreach ($find->query('./td[contains(concat(" ", @class, " "), " n ")]', $row) as $cell) {
                /** @var DOMElement $cell */
                $numbers[$cell->getAttribute('data-l')] = trim(preg_replace('/\s+/u', ' ', $cell->textContent));
            }
            $rows[] = array_filter([...$numbers, 'Qeyd' => implode(', ', array_unique(explode(', ', implode(', ', $said))))], filled(...));
            $names[] = trim(preg_replace('/\s+/u', ' ', $find->query('./td', $row)->item(0)->textContent));
        }

        return [$rows, $names];
    }

    /** @return array{list<array<string, string>>, list<string>} the same of the Excel file, as the page would write it, and the words above the table */
    private function numbersOfExcel(string $report, array $chosen): array
    {
        $path = $this->tempFile();
        file_put_contents($path, $this->get(route('summary.excel', [$report, ...$chosen]))->assertOk()->streamedContent());
        $sheet = IOFactory::load($path)->getActiveSheet();
        [$names, $rows, $words] = [[], [], []];
        foreach ($sheet->toArray(null, false, false, true) as $index => $values) {
            $filled = array_filter($values, filled(...));
            if ($names === []) {
                // The names of the columns stand in the first row that is not the title or what was chosen.
                count($filled) > 1 ? $names = $values : $words[] = (string) $values['A'];
            } elseif (count($filled) < 2) {
                // Below the table stand the remarks.
                break;
            } else {
                $rows[] = [];
                foreach ($filled as $column => $value) {
                    $style = $sheet->getStyle("{$column}{$index}");
                    if ($names[$column] === 'Qeyd') {
                        $rows[array_key_last($rows)]['Qeyd'] = preg_replace('/\s+/u', ' ', $value);
                    } elseif ($style->getAlignment()->getHorizontal() === 'right') {
                        $text = is_string($value) ? $value : ($style->getNumberFormat()->getFormatCode() === '#,##0.00' ? azn(BigDecimal::of((string) $value)->toScale(2, RoundingMode::HalfUp)) : qty((string) $value));
                        $rows[array_key_last($rows)][$names[$column]] = preg_replace('/\s+/u', ' ', $text);
                    }
                }
            }
        }

        return [$rows, $words];
    }

    /** @return list<array<string, string>> all pages one after the other */
    private function numbersOfPages(string $report, array $chosen): array
    {
        [$rows, $page] = [[], 1];
        do {
            $html = $this->get(route('summary.'.self::NAMES[$report], [...$chosen, 'sehife' => $page++]))->assertOk()->getContent();
            $rows = [...$rows, ...$this->numbers($html)[0]];
        } while (str_contains($html, 'Növbəti səhifə') && preg_match('/rel="next"|sehife='.$page.'/', $html));

        return $rows;
    }

    public function test_page_excel_and_paper_have_the_same_rows(): void
    {
        $this->spendOnEverything();
        // Something came without a price, and something was used that no report speaks of: small words stand below the numbers.
        $nails = $this->line('3', '14', more: ['name' => 'Mismar']);
        $this->receive($this->ordered($nails, '10', null), '10');
        $this->receive($this->ordered($nails, '4', '2'), '4');
        $this->move($nails, 'ver', '8')->assertSessionHasNoErrors();
        $this->useOnSite($nails, '8');
        $this->switchTo('director');
        $id = $this->project->id;
        $whole = ['layihe' => $id, 'dovr' => 'butun'];
        $said = [];
        $choices = [
            ['plan-fakt', ['layihe' => $id]], ['plan-fakt', ['layihe' => $id, 'bina' => 'B02']], ['plan-fakt', ['layihe' => $id, 'q' => 'divar']],
            ['xercler', [...$whole, 'nov' => 'material']], ['xercler', [...$whole, 'nov' => 'itki']], ['xercler', [...$whole, 'nov' => 'is']], ['xercler', [...$whole, 'nov' => 'catdirilma']],
            ['xercler', [...$whole, 'nov' => 'k'.DB::table('expenses')->value('category_id')]], ['xercler', ['dovr' => 'butun', 'nov' => 'material']], ['xercler', ['layihe' => $id, 'bas' => '2026-12-20', 'son' => '2026-12-23', 'nov' => 'material']],
            ['xercler', [...$whole, 'bina' => 'B02', 'nov' => 'material']],
            ['hesablasma', []], ['hesablasma', ['kim' => "t{$this->supplier->id}", 'dovr' => 'butun']], ['hesablasma', ['kim' => "t{$this->supplier->id}", 'bas' => '2026-12-23']], ['hesablasma', ['kim' => 'u'.DB::table('performers')->value('id'), 'dovr' => 'butun']],
            ['sifarisciler', []], ['sifarisciler', ['layihe' => $id]], ['sifarisciler', ['gun' => '2026-12-01', 'layihe' => $id]],
        ];
        foreach ($choices as [$report, $chosen]) {
            $what = $report.' '.json_encode($chosen);
            $html = $this->get(route('summary.print', [$report, ...$chosen]))->assertOk()->getContent();
            [$paper] = $this->numbers($html);
            $this->assertNotEmpty($paper, $what);
            [$excel, $words] = $this->numbersOfExcel($report, $chosen);
            // Excel has some more columns, and nothing in the others is different.
            $known = array_flip(array_keys(array_merge(...$paper)));
            $said = [...$said, ...array_column($paper, 'Qeyd')];
            $this->assertSame($paper, array_map(fn (array $row) => array_intersect_key($row, $known), $excel), $what);
            $pages = $this->numbersOfPages($report, $chosen);
            // On the page the total stands above the rows, on the others it is the last of them.
            $this->assertContains(count($paper) - count($pages), [0, 1], $what);
            $this->assertSame(array_slice($paper, 0, count($pages)), $pages, $what);
            // What was chosen is said by all three.
            foreach (array_filter(array_slice($words, 1), filled(...)) as $word) {
                $this->assertStringContainsString(e($word), $html, $what);
                $this->get(route('summary.'.self::NAMES[$report], $chosen))->assertSee($word);
            }
        }
        $this->assertSame(['hesabatda yoxdur', 'natamam'], array_values(array_filter(['hesabatda yoxdur', 'natamam'], fn (string $word) => str_contains(implode('|', $said), $word))));
    }

    public function test_everybody_finds_the_reports_that_are_open_to_him(): void
    {
        [$plan, $costs, $statement, $customers] = $all = ['Plan və fakt', 'Bütün xərclər', 'Hesablaşma çıxarışı', 'Sifarişçilərlə hesablaşma'];
        foreach (['director' => $all, 'pricer' => [$plan, $costs], 'manager' => [$plan, $customers], 'finance' => [$plan, $statement, $customers]] as $who => $open) {
            preg_match_all('/<a class="row" href="([^"]+)"><strong>([^<]+)</u', $this->switchTo($who)->get(route('summary'))->assertOk()->getContent(), $found);
            $this->assertSame($open, $found[2], $who);
            foreach ($found[1] as $url) {
                $this->get($url)->assertOk();
            }
        }
        // From one to the next what was chosen goes along, and only to those that are open.
        $page = $this->switchTo('manager')->get(route('summary.plan', ['layihe' => $this->project->id, 'bina' => 'B01']))->assertOk()->getContent();
        $this->assertSame(1, preg_match('/<nav class="tabs" aria-label="Hesabatlar">(.*?)<\/nav>/su', $page, $nav));
        preg_match_all('/<a href="([^"]+)"[^>]*>([^<]+)</u', $nav[1], $found);
        $this->assertSame([$plan, $customers], $found[2]);
        $this->assertSame(route('summary.customers', ['layihe' => $this->project->id, 'bina' => 'B01']), html_entity_decode($found[1][1]));
        // Whoever has only one of them is there at once.
        foreach (['estimator' => 'plan', 'buyer' => 'statement'] as $who => $only) {
            $this->switchTo($who)->get(route('summary'))->assertRedirect(route("summary.{$only}"));
            $this->get(route("summary.{$only}"))->assertOk();
        }
        foreach (['foreman', 'storekeeper', 'admin', 'customer'] as $who) {
            $this->switchTo($who)->get(route('summary'))->assertForbidden();
            foreach (array_keys(SummaryController::REPORTS) as $report) {
                foreach (['summary.'.self::NAMES[$report] => [], 'summary.excel' => [$report], 'summary.print' => [$report]] as $route => $what) {
                    $this->get(route($route, $what))->assertForbidden();
                }
            }
        }
    }

    /** A document is a link only for whoever may open it, with the tick for costs and without. The kinds of costs and the accounts are read too; of every sort of page one is enough, its right is always the same. */
    public function test_every_link_opens_for_whoever_reads_it(): void
    {
        $this->spendOnEverything();
        $this->signed(['amount' => '2200']);
        $this->changeAsked()->forceFill(['status' => 'approved', 'amount' => '100', 'days' => 0, 'decided_by' => $this->people['director']->id, 'decided_at' => now()])->save();
        $extra = ExtraMaterial::create(['project_id' => $this->project->id, 'site_id' => $this->project->sites()->value('id'), 'name' => 'Vint', 'unit' => 'ədəd', 'reason' => 'Lazımdır', 'user_id' => $this->people['pricer']->id]);
        $this->bring($extra, '10', '3');
        $id = $this->project->id;
        $people = array_intersect_key($this->people, array_flip(['director', 'manager', 'finance', 'buyer', 'customer']));
        foreach (['manager', 'estimator', 'buyer', 'storekeeper'] as $role) {
            $this->project->members()->attach($people["{$role} with the tick"] = $this->person("{$role}-plus", [Role::from($role)], costs: true));
        }
        $first = [route('summary'), route('projects.result', $id), route('projects.result', [$id, 'hisse' => 'owing']), route('projects.show', $id), route('extras', $id), route('projects.finish', $id), ...array_map(fn (string $name) => route("summary.{$name}", ['layihe' => $id, 'dovr' => 'butun']), self::NAMES)];
        $opened = [];
        foreach ($people as $who => $user) {
            [$todo, $known] = [array_fill_keys($first, 'the first page'), []];
            while ($todo) {
                [$url, $from] = [array_key_first($todo), array_shift($todo)];
                $answer = $this->switchTo($user)->get($url);
                if (in_array($url, $first, true) && in_array($answer->getStatusCode(), [302, 403], true)) {
                    continue;
                }
                $this->assertSame(200, $answer->getStatusCode(), "{$who}: {$url}, found on {$from}");
                if (! in_array($url, $first, true) && ! preg_match('/(xercler\?.*nov=|hesablasma\?.*kim=)/', $url)) {
                    continue;
                }
                preg_match_all('/<a[^>]* href="([^"#]+)/', preg_replace('/^.*<main[^>]*>/s', '', $answer->getContent()), $links);
                foreach (array_unique(array_map(html_entity_decode(...), $links[1])) as $link) {
                    $route = Route::getRoutes()->match(Request::create($link))->getName();
                    parse_str((string) parse_url($link, PHP_URL_QUERY), $chosen);
                    $sort = implode(' ', [$route, ...array_intersect_key($chosen, ['nov' => 1, 'kim' => 1, 'hisse' => 1, 'movqesiz' => 1])]);
                    if (! isset($known[$sort])) {
                        $known[$sort] = true;
                        $todo[$link] ??= $url;
                    }
                }
            }
            $opened[$who] = count($known);
        }
        // Who sees no report finds only what stands on the page of the project.
        $this->assertGreaterThan(30, $opened['director']);
        $this->assertLessThan(15, $opened['customer']);
    }

    /** The cards of a supplier, a master and a customer, the store, the check and plan and fact lead further, and only whom the other page is open to. */
    public function test_the_cards_lead_to_the_reports(): void
    {
        [$stock, $check] = [route('stock', $this->project->id), route('check', $this->project->id)];
        $this->spendOnEverything();
        $performer = Deal::sole()->performer_id;
        $supplier = Invoice::sole()->supplier_id;
        $statement = fn (string $whom): string => 'href="'.route('summary.statement', ['kim' => $whom]).'"';
        $customer = 'href="'.route('summary.customers', ['sifarisci' => $this->project->customer_id]).'"';
        $extras = 'href="'.route('extras', $this->project->id).'"';
        foreach (['finance' => true, 'director' => true, 'buyer' => true, 'manager' => false] as $who => $isOpen) {
            $this->assertSame($isOpen, str_contains($this->switchTo($who)->get(route('suppliers.show', $supplier))->assertOk()->getContent(), $statement("t{$supplier}")), "supplier for {$who}");
        }
        foreach (['finance' => true, 'director' => true, 'foreman' => false] as $who => $isOpen) {
            $this->assertSame($isOpen, str_contains($this->switchTo($who)->get(route('performers.show', $performer))->assertOk()->getContent(), $statement("u{$performer}")), "master for {$who}");
        }
        $this->assertStringContainsString($customer, $this->switchTo('director')->get(route('customers.edit', $this->project->customer_id))->assertOk()->getContent());
        // The debt of the card is what the account of the statement ends with: 1 400 of the invoice less 300, and 450 of the master.
        $this->assertStringContainsString('1 100,00', $this->said($this->get(route('suppliers.show', $supplier))));
        $this->assertStringContainsString('Son qalıq L-001 23.12.2026 1 100,00', $this->said($this->get(route('summary.statement', ['kim' => "t{$supplier}"]))->assertOk()));

        // Nobody has ever bought anything beside the estimate, so nobody is sent there.
        foreach ([$stock, $check] as $page) {
            $this->get($page)->assertOk()->assertDontSee($extras, false);
        }
        $extra = ExtraMaterial::create(['project_id' => $this->project->id, 'site_id' => $this->project->sites()->value('id'), 'name' => 'Vint', 'unit' => 'ədəd', 'reason' => 'Lazımdır', 'user_id' => $this->people['pricer']->id]);
        $this->bring($extra, '10', '3');
        $this->switchTo('estimator')->post(route('extras.approve', $extra->id))->assertSessionHasNoErrors();
        $this->move($extra->refresh(), 'ver', '10')->assertSessionHasNoErrors();
        $this->useOnSite($extra, '10');
        foreach ([$stock, $check] as $page) {
            $this->switchTo('director')->get($page)->assertOk()->assertSee($extras, false);
        }
        $this->get(route('summary.plan', ['layihe' => $this->project->id]))->assertOk()->assertSeeInOrder([$extras, 'Smetadan kənar material', '30,00'], false);
    }

    public function test_the_kind_stands_among_the_filters_too(): void
    {
        $this->spendOnEverything();
        $kinds = function (string $who, array $chosen = []): array {
            $page = $this->switchTo($who)->get(route('summary.costs', ['layihe' => $this->project->id, 'dovr' => 'butun', ...$chosen]))->assertOk()->getContent();
            $this->assertSame(1, preg_match('/<select[^>]*name="nov".*?<\/select>/su', $page, $found));
            $this->assertSame(0, preg_match('/<input[^>]*name="nov"/', $page));
            preg_match_all('/<option value="([^"]*)"([^>]*)>([^<]*)</u', $found[0], $all);

            return [array_combine($all[1], $all[3]), $all[1][array_search(true, array_map(fn (string $more) => str_contains($more, 'selected'), $all[2]), true)]];
        };
        [$all, $chosen] = $kinds('director', ['nov' => 'itki']);
        $this->assertSame('itki', $chosen);
        $this->assertSame(['Bütün növlər', 'Material', 'İtki', 'İş haqqı'], [$all[''], $all['material'], $all['itki'], $all['is']]);
        // Whoever may not see who has earned what cannot ask for it either.
        [$all, $chosen] = $kinds('pricer', ['nov' => 'is']);
        $this->assertSame(['', false, false], [$chosen, isset($all['is']), isset($all['texnika'])]);
    }

    public function test_a_building_leads_to_all_that_it_has_cost(): void
    {
        $this->spendOnEverything();
        [$text, $chosen] = ['Bu binanın bütün xərcləri', ['layihe' => $this->project->id, 'bina' => 'B02', 'q' => 'divar']];
        $page = $this->switchTo('director')->get(route('summary.plan', $chosen))->assertOk()->getContent();
        $this->assertSame(1, preg_match('/<a href="([^"]+)">'.$text.'/u', $page, $found));
        $said = $this->said($this->get(html_entity_decode($found[1]))->assertOk());
        $this->assertStringContainsString('B02', $said);
        $this->assertStringContainsString('Bütün dövr', $said);
        // The words belong to the lines alone: all costs of the building are asked for.
        $this->assertStringNotContainsString('q=divar', $found[1]);
        $this->get(route('summary.plan', ['layihe' => $this->project->id]))->assertOk()->assertDontSee($text);
        // Whoever may not see what things cost has nothing to open there.
        $this->switchTo('estimator')->get(route('summary.plan', $chosen))->assertOk()->assertDontSee($text);
    }

    /** Without a kind the page shows the kinds, and Excel and the paper have every row of every one of them. */
    public function test_the_kinds_add_up_to_what_excel_has(): void
    {
        $this->spendOnEverything();
        $this->switchTo('director');
        $chosen = ['layihe' => $this->project->id, 'dovr' => 'butun'];
        [$excel] = $this->numbersOfExcel('xercler', $chosen);
        $sum = fn (array $rows) => (string) array_reduce($rows, fn (BigDecimal $sum, array $row) => $sum->plus(str_replace(["\u{A0}", ' ', ','], ['', '', '.'], $row['Məbləğ, AZN'])), BigDecimal::zero());
        $total = array_pop($excel);
        $this->assertGreaterThan(60, count($excel));
        $this->assertSame($sum([$total]), $sum($excel));
        $this->assertSame($sum([$total]), $sum($this->numbersOfPages('xercler', $chosen)));
    }

    /** A day goes far: into the words on top, into the name of a file and into the query itself. */
    public function test_a_day_that_is_none_is_said_at_its_field_and_nothing_is_counted(): void
    {
        $this->receive($this->ordered($line = $this->line('1', '100'), '100', '12'), '100');
        $this->move($line, 'ver', '100')->assertSessionHasNoErrors();
        $this->approve($this->reported([[$line, '10']], [[$line, '10']]))->assertSessionHasNoErrors();
        $supplier = "t{$this->supplier->id}";
        $this->switchTo('director');
        foreach (["2026-12-01' or '1'='1", "x') ; drop table projects; --", '2026-13-40', '2026-02-30', '0001-01-01', '99999-01-01', 'yesterday', '31.12.2026'] as $wrong) {
            foreach ([['xercler', ['bas' => $wrong, 'kim' => $supplier], 'bas'], ['xercler', ['son' => $wrong], 'son'], ['hesablasma', ['bas' => $wrong, 'kim' => $supplier], 'bas'], ['hesablasma', ['son' => $wrong, 'kim' => $supplier], 'son'], ['sifarisciler', ['gun' => $wrong], 'gun']] as [$report, $chosen, $field]) {
                $page = $this->get(route('summary.'.self::NAMES[$report], $chosen))->assertOk()->assertDontSee('Excel-də götür');
                $this->assertMatchesRegularExpression('/name="'.$field.'"[^>]*>\s*<p class="wrong"/', $page->getContent(), "{$report} {$wrong}");
                foreach (['summary.excel', 'summary.print'] as $route) {
                    $this->get(route($route, [$report, ...$chosen]))->assertRedirect(route('summary.'.self::NAMES[$report], $chosen));
                }
            }
        }
        $this->get(route('summary.costs', ['bas' => '2026-12-20', 'son' => '2026-12-10']))->assertOk()->assertSee('Dövrün sonu əvvəlindən tez ola bilməz.')->assertDontSee('Excel-də götür');
        // One day alone is enough.
        $this->get(route('summary.costs', ['bas' => '2026-12-20']))->assertOk()->assertSee('Excel-də götür')->assertSee('120,00');
        $this->get(route('summary.costs', ['son' => '2026-12-20']))->assertOk()->assertSee('Seçdiyiniz dövrdə heç nə yoxdur.');
        $this->get(route('summary.customers', ['gun' => '2027-05-01']))->assertOk()->assertSee('23.12.2026 tarixinə');
    }

    /** An empty page says why it is empty and what to do, and not something about a period that nobody has chosen. */
    public function test_an_empty_report_says_what_to_do(): void
    {
        $id = $this->project->id;
        $said = fn (string $report, array $chosen = [], string $who = 'director') => $this->said($this->switchTo($who)->get(route("summary.{$report}", $chosen))->assertOk()->assertDontSee('Excel-də götür'));
        $other = Project::forceCreate(['code' => 'L-002', 'name' => 'Körpü', 'customer_id' => $this->project->customer_id, 'status' => 'active']);
        $other->members()->attach($this->people['manager']);
        $empty = [
            ['plan', [], 'Layihə seçin.'], ['plan', ['layihe' => $id], 'Bu layihədə hələ smeta yoxdur. Smeta yüklənəndə mövqelər burada görünəcək.'], ['costs', ['layihe' => $id, 'dovr' => 'butun'], 'Seçdiyiniz dövrdə heç nə yoxdur. Başqa dövr və ya layihə seçin.'],
            ['statement', [], 'Bu gün borc və avans yoxdur. İnvoys, hesablama və ya xərc yazılanda burada görünəcək.'], ['statement', ['kim' => "t{$this->supplier->id}"], 'Seçdiyiniz dövrdə heç nə yoxdur. Başqa dövr və ya layihə seçin.'],
        ];
        foreach ($empty as [$report, $chosen, $text]) {
            $this->assertStringContainsString($text, $said($report, $chosen), $report);
        }
        $line = $this->line('1', '100', more: ['name' => 'Beton']);
        $this->receive($this->ordered($line, '100', '12'), '100');
        $this->invoice([[$line, '100', '12']]);
        $this->assertStringContainsString('Seçiminizə uyğun mövqe yoxdur. Başqa bina və ya söz seçin.', $said('plan', ['layihe' => $id, 'q' => 'kərpic']));
        $this->assertStringContainsString('Bu adla borc və ya avans yoxdur. Başqa ad yazın.', $said('statement', ['ad' => 'Kərpic zavodu']));
        // Everything is over and nobody owes anything: the project still opens when somebody asks for it.
        DB::table('projects')->update(['status' => 'handed']);
        $this->assertStringContainsString('Davam edən və ya ödənişi qalan layihə yoxdur. Təhvil verilmiş və ya bağlanmış layihəni siyahıdan seçin.', $said('customers'));
        $this->get(route('summary.customers', ['layihe' => $id]))->assertOk()->assertSee('Excel-də götür');
        // No line has anything left to buy, and the page of the result says so instead of standing there without a word.
        $this->assertStringContainsString('Alınmalı material Burada mövqe yoxdur.', $this->said($this->get(route('projects.result', [$id, 'hisse' => 'purchase']))->assertOk()));
    }

    /** The list of all debts is about today, and somebody is found in it by a part of the name. */
    public function test_a_debt_is_found_by_the_name(): void
    {
        $this->spendOnEverything();
        $page = $this->switchTo('director')->get(route('summary.statement', ['bas' => '2026-12-01', 'son' => '2026-12-10']))->assertOk();
        $this->assertSame(1, preg_match('/<input[^>]*name="ad"/', $page->getContent()));
        $said = $this->said($page);
        $this->assertStringContainsString('Hesablaşma çıxarışı 23.12.2026 tarixinə.', $said);
        $this->assertStringNotContainsString('01.12.2026', $said);
        foreach (['Metal MMC', 'Elşən', 'Ödənilməmiş xərclər'] as $row) {
            $this->assertStringContainsString($row, $said);
        }
        $said = $this->said($this->get(route('summary.statement', ['ad' => 'elsen']))->assertOk());
        $this->assertStringContainsString('Ad: elsen', $said);
        $this->assertStringContainsString('Elşən 450,00', $said);
        $this->assertStringNotContainsString('Metal MMC', $said);
        // One account has a period and no such field.
        $page = $this->get(route('summary.statement', ['kim' => "t{$this->supplier->id}", 'dovr' => 'butun']))->assertOk();
        $this->assertSame(0, preg_match('/<input[^>]*name="ad"/', $page->getContent()));
        // Terms about a line of the estimate need no title. What was earned by them is called the same in the account and among the costs, and not by the name of the master.
        DB::table('deals')->update(['title' => null]);
        $name = 'Hesablama № '.DB::table('accruals')->value('id');
        $account = $this->said($this->get(route('summary.statement', ['kim' => 'u'.DB::table('performers')->value('id'), 'dovr' => 'butun']))->assertOk());
        $costs = $this->said($this->get(route('summary.costs', ['nov' => 'is', 'dovr' => 'butun']))->assertOk());
        $this->assertStringContainsString($name, $account);
        $this->assertMatchesRegularExpression("/{$name} .*Elşən/u", $costs);
    }

    /** In the first days of a month the report begins with the month before, but the sum that was pressed is of today. */
    public function test_a_debt_opens_the_account_that_makes_it(): void
    {
        $this->receive($this->ordered($line = $this->line('1', '100'), '100', '12'), '100');
        $this->invoice([[$line, '60', '12']]);
        $this->travelTo('2027-01-05 10:00');
        $this->invoice([[$line, '40', '12']]);
        $this->switchTo('director');
        foreach ([[], ['bas' => '2026-12-01', 'son' => '2026-12-31'], ['son' => '2026-12-31'], ['dovr' => 'butun'], ['bas' => '2027-01-02']] as $chosen) {
            $list = $this->get(route('summary.statement', $chosen))->assertOk()->getContent();
            $this->assertStringContainsString('Metal MMC 1 200,00', $this->said($this->get(route('summary.statement', $chosen))));
            $this->assertSame(1, preg_match('/href="([^"]*kim=t'.$this->supplier->id.'[^"]*)"/', $list, $link));
            $this->assertStringContainsString('Borc, AZN 1 200,00', $this->said($this->get(html_entity_decode($link[1]))->assertOk()), json_encode($chosen));
        }
    }

    /** A director belongs to no team, but he writes as well. */
    public function test_what_somebody_has_written(): void
    {
        $this->project->members()->detach($this->people['director']);
        $this->accrue($this->deal('Elşən', 'fixed', '450', $this->line('1', '100')), who: 'director');
        $this->spend('100');
        $said = fn (string $who) => $this->said($this->switchTo('director')->get(route('summary.costs', ['layihe' => $this->project->id, 'dovr' => 'butun', 'yazan' => $this->people[$who]->id]))->assertOk()->assertSee('Yazan: '.$this->people[$who]->full_name));
        $this->assertStringContainsString('Cəmi, AZN 450,00', $said('director'));
        $this->assertStringContainsString('Cəmi, AZN 100,00', $said('finance'));
    }

    /** Until the end of the month means until today: nobody knows what is owed on a day that is still to come. */
    public function test_a_period_ends_today_at_the_latest(): void
    {
        $this->receive($this->ordered($line = $this->line('1', '100'), '100', '12'), '100');
        $this->invoice([[$line, '100', '12']]);
        $said = $this->said($this->switchTo('director')->get(route('summary.statement', ['kim' => "t{$this->supplier->id}", 'bas' => '2026-12-01', 'son' => '2026-12-31']))->assertOk());
        $this->assertStringContainsString('01.12.2026 – 23.12.2026', $said);
        $this->assertStringContainsString('Son qalıq L-001 23.12.2026 1 200,00', $said);
        $this->assertStringContainsString('Ödənilməmiş invoyslar', $said);
        $this->assertStringNotContainsString('31.12.2026', $said);
    }

    /** A month that nobody has confirmed and a delivery without a price: every place that names the cost says that it is not all. */
    public function test_the_actual_cost_is_a_part_everywhere(): void
    {
        $work = $this->line('1', '500', more: ['name' => 'Suvaq', 'kind' => 'work', 'purchase_price' => null, 'labor_price' => '8', 'sale_price' => '10']);
        $this->spend('100');
        $id = $this->project->id;
        $places = ['panel' => [], 'projects.show' => [$id], 'projects.result' => [$id], 'summary.costs' => ['layihe' => $id, 'dovr' => 'butun'], 'summary.plan' => ['layihe' => $id]];
        $part = fn (string $route, array $of) => preg_match('/100,00( AZN)? natamam|dəyəri natamam −100,00/u', $this->said($this->switchTo('director')->get(route($route, $of))->assertOk())) === 1;
        foreach ($places as $route => $of) {
            $this->assertFalse($part($route, $of), $route);
        }
        $this->deal('Elşən', 'volume', '8', $work);
        $this->approve($this->reported([[$work, '100']]))->assertSessionHasNoErrors();
        foreach ($places as $route => $of) {
            $this->assertTrue($part($route, $of), $route);
        }
        // A month or one kind is not the cost of the project, and nothing of it is missing there.
        $this->assertFalse($part('summary.costs', ['layihe' => $id, 'bas' => '2026-12-01']));
        foreach (['plan-fakt' => ['layihe' => $id], 'xercler' => ['layihe' => $id, 'dovr' => 'butun']] as $report => $chosen) {
            [$rows] = $this->numbersOfExcel($report, $chosen);
            $this->assertSame('natamam', end($rows)['Qeyd'] ?? null, $report);
        }
    }

    /** Lists instead of texts, numbers without end, somebody else's project: nobody gets an error of the server. */
    public function test_whatever_stands_in_the_address(): void
    {
        $this->line('1', '100');
        $other = $this->makeProject('Başqa');
        $this->switchTo('director');
        foreach (SummaryController::REPORTS as $report => $about) {
            $address = 'summary.'.self::NAMES[$report];
            foreach (['bina' => 'yoxdur', 'q' => "%'_\\", 'mesul' => '99999999999999999999', 'nov' => 'k999999999', 'usta' => '-1', 'yazan' => 'abc', 'movqe' => '1', 'movqesiz' => 'x', 'kim' => 't99999999999999999999', 'ad' => '%', 'sifarisci' => '0', 'sehife' => '99999999999'] as $key => $odd) {
                $status = $this->get(route($address, ['layihe' => $this->project->id, 'dovr' => 'butun', $key => $odd]))->getStatusCode();
                $this->assertContains($status, [200, 404], "{$report} {$key}");
                $status = $this->get(route('summary.excel', [$report, 'layihe' => $this->project->id, 'dovr' => 'butun', $key => $odd]))->getStatusCode();
                $this->assertContains($status, [200, 404], "{$report} {$key}");
            }
            $this->get(route($address, ['layihe' => '424242']))->assertNotFound();
        }
        $this->project->members()->detach($this->people['manager']->id);
        $other->members()->attach($this->people['manager']->id);
        $this->switchTo('manager')->get(route('summary.plan', ['layihe' => $this->project->id]))->assertNotFound();
        $this->get(route('summary.excel', ['plan-fakt', 'layihe' => $this->project->id]))->assertNotFound();
    }

    public function test_too_much_for_paper(): void
    {
        $table = new Table(['name' => ['Ad', Table::TEXT, 10]], Table::PAPER + 1, fn (int $from, ?int $many) => []);
        $this->assertGreaterThan(Table::PAPER, $table->count);
        $line = $this->line('1', '100');
        $rows = [];
        foreach (range(1, Table::PAPER) as $index) {
            $rows[] = ['estimate_id' => $line->estimate_id, 'site_id' => $line->site_id, 'position' => $index + 1, 'seq' => (string) ($index + 1), 'section' => 'Dam işləri', 'name' => 'Boru', 'kind' => 'both', 'unit' => 'm', 'quantity' => '1', 'sale_price' => '1'];
        }
        foreach (array_chunk($rows, 100) as $some) {
            EstimateLine::insert($some);
        }
        $this->switchTo('director')->get(route('summary.print', ['plan-fakt', 'layihe' => $this->project->id]))->assertOk()->assertSee('Çap üçün çox uzundur')->assertDontSee('onclick="print()"', false);
        $this->get(route('summary.excel', ['plan-fakt', 'layihe' => $this->project->id]))->assertOk();
    }
}
