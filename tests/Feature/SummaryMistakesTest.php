<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\DailyReport;
use App\Models\Deal;
use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Support\Control\Cabinet;
use App\Support\Money\ProjectMoney;
use App\Support\Money\Sums;
use App\Support\Money\Wages;
use App\Support\Notices;
use App\Support\Role;
use App\Support\Summary\Costs;
use App\Support\Summary\Overspent;
use App\Support\Summary\Statement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\BuildsProject;
use Tests\TestCase;

/** What a reviewer has found in the reports, in the cabinet and at the closing of a project. */
class SummaryMistakesTest extends TestCase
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
        (new Contract)->forceFill(['project_id' => $this->project->id, 'number' => 'M-1', 'dated_on' => today(), 'vat' => 'ƏDV-siz', 'starts_on' => today(), 'ends_on' => '2027-06-30', 'customer_name' => 'Sifarişçi MMC', 'representative' => 'Əli', 'manager_id' => $this->people['manager']->id, 'amount' => $amount, 'estimate_amount' => $amount, 'budget' => '0', 'unpriced' => 0, 'user_id' => $this->people['director']->id, 'form_key' => $this->key()])->save();
    }

    private function openReports(): void
    {
        $page = route('cabinet.files', $this->project->id);
        $this->switchTo('manager');
        $this->post(route('cabinet.sections', $this->project->id), ['sections' => ['hesabatlar'], 'version' => $this->versionOf($page)])->assertSessionHasNoErrors();
    }

    /** The manager approves it and answers what the customer reads. */
    private function told(DailyReport $report, bool $visible, ?string $note): void
    {
        preg_match('/name="version" value="([^"]+)"/', $this->switchTo('manager')->get(route('reports.show', $report->id))->getContent(), $found);
        $this->post(route('reports.approve', $report->id), ['version' => $found[1] ?? '', 'customer_note' => $note, ...$visible ? ['visible' => '1'] : []])->assertSessionHasNoErrors();
    }

    /** Later, on the page of the approved report. */
    private function noteLater(DailyReport $report, bool $visible, ?string $note): void
    {
        preg_match('/name="version" value="([^"]+)"/', $this->switchTo('manager')->get(route('reports.show', $report->id))->getContent(), $found);
        $this->post(route('cabinet.note', [$this->project->id, $report->id]), ['version' => $found[1] ?? '', 'customer_note' => $note, ...$visible ? ['visible' => '1'] : []])->assertSessionHasNoErrors()->assertSessionHas('success');
    }

    private function customerReads(): string
    {
        return $this->said($this->switchTo('customer')->get(route('cabinet.reports', $this->project->id))->assertOk());
    }

    /** A representative of the customer who also works here as a foreman, a storekeeper or a buyer. */
    public function test_a_closed_section_stays_closed_for_a_customer_with_a_second_role(): void
    {
        $this->signed('200000');
        $this->income($this->account(), '777.77');
        foreach ([Role::Foreman, Role::Storekeeper, Role::Buyer] as $role) {
            $who = $this->person("sifarişçi {$role->value}", [Role::Customer, $role]);
            $this->project->members()->attach($who);
            $this->assertFalse($who->seesSettlements());
            foreach (Cabinet::PAGES as $page) {
                $this->switchTo($who)->get(route($page, $this->project->id))->assertNotFound();
            }
        }
        // Whoever opens them looks first.
        $this->switchTo('manager')->get(route('cabinet.payments', $this->project->id))->assertOk()->assertSee('Sifarişçi bu bölməni görmür.');
        $this->post(route('cabinet.sections', $this->project->id), ['sections' => ['odenisler'], 'version' => $this->versionOf(route('cabinet.files', $this->project->id))])->assertSessionHasNoErrors();
        $this->assertStringContainsString('777,77', $this->said($this->switchTo($who)->get(route('cabinet.payments', $this->project->id))->assertOk()->assertDontSee('Sifarişçi bu səhifəni belə görür.')));
    }

    public function test_a_report_that_was_hidden_stays_hidden_after_its_correction(): void
    {
        $line = $this->line('1', '100');
        $this->openReports();
        $old = $this->reported([[$line, '10']], daysAgo: 1);
        $this->told($old, true, 'Beton səhər tökülüb');
        $this->switchTo('foreman')->post(route('reports.correct', $old->id), ['reason' => 'Səhv ölçülüb'])->assertSessionHasNoErrors();
        // While the correction is being written, the manager takes the report away from the customer.
        $this->noteLater($old, false, null);
        $this->assertStringNotContainsString('Beton səhər tökülüb', $this->customerReads());
        $new = DailyReport::where('corrects_id', $old->id)->sole();
        $this->switchTo('foreman')->post(route('reports.send', $new->id))->assertSessionHasNoErrors();
        $this->approve($new->refresh(), 'director')->assertSessionHasNoErrors();
        $this->assertStringNotContainsString('Beton səhər tökülüb', $this->customerReads());
    }

    /** The manager is asked on the page of the correction, and finds there what stands today. */
    public function test_a_correction_keeps_what_the_customer_was_told_meanwhile(): void
    {
        $line = $this->line('1', '100');
        $this->openReports();
        $old = $this->reported([[$line, '10']], daysAgo: 1);
        $this->told($old, false, null);
        $this->switchTo('foreman')->post(route('reports.correct', $old->id), ['reason' => 'Səhv ölçülüb'])->assertSessionHasNoErrors();
        $this->noteLater($old, true, 'Beton səhər tökülüb');
        $this->assertStringContainsString('Beton səhər tökülüb', $this->customerReads());
        $new = DailyReport::where('corrects_id', $old->id)->sole();
        $this->switchTo('foreman')->post(route('reports.send', $new->id))->assertSessionHasNoErrors();
        $page = $this->switchTo('manager')->get(route('reports.show', $new->id))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<input[^>]*name="visible"[^>]*checked/', $page);
        $this->assertMatchesRegularExpression('/<textarea[^>]*name="customer_note"[^>]*>Beton səhər tökülüb</u', $page);
        // Somebody writes another comment while that page is open: the old page does not wipe it out.
        preg_match('/name="version" value="([^"]+)"/', $page, $mark);
        $this->noteLater($old, true, 'Beton axşam tökülüb');
        $this->post(route('reports.approve', $new->id), ['version' => $mark[1], 'customer_note' => 'Beton səhər tökülüb', 'visible' => '1'])->assertSessionHasErrors('project');
        $this->approve($new->refresh(), 'director')->assertSessionHasNoErrors();
        $this->assertStringContainsString('Beton axşam tökülüb', $this->customerReads());
    }

    /** The button on this page asks nothing, because the building was handed over when it was opened. */
    public function test_an_old_page_does_not_close_a_building_that_is_not_handed_over_any_more(): void
    {
        $this->handOver('2026-12-20')->assertSessionHas('success');
        $mark = $this->switchTo('director')->versionOf(route('projects.finish', $this->project->id));
        $this->takeHandoverBack('İş davam edir', 'manager')->assertSessionHas('success');
        $this->switchTo('director')->post(route('projects.close', $this->project->id), ['version' => $mark])->assertSessionHasErrors('project');
        $this->assertSame('active', $this->project->refresh()->status);
    }

    public function test_a_closed_project_does_not_promise_a_price_with_an_invoice_that_cannot_be_written(): void
    {
        $line = $this->line('1', '100', more: ['purchase_price' => '10']);
        $this->bring($line, '50', null);
        $this->move($line, 'ver', '30')->assertSessionHasNoErrors();
        $this->approve($this->reported([[$line, '30']], [[$line, '30']]))->assertSessionHasNoErrors();
        $this->closeProject()->assertSessionHas('success');
        $said = $this->said($this->switchTo('director')->get(route('projects.show', $this->project->id))->assertOk());
        $this->assertStringContainsString('Alış qiyməti məlum deyil', $said);
        $this->assertStringNotContainsString('İnvoys yazılanda qiymət özü görünəcək', $said);
        $this->assertStringContainsString('Layihə bağlıdır: invoys yalnız layihə yenidən açılandan sonra yazıla bilər.', $said);
        $this->reopenProject('İnvoys gəlib')->assertSessionHas('success');
        $this->assertStringContainsString('İnvoysu yazın', $this->said($this->switchTo('director')->get(route('projects.show', $this->project->id))->assertOk()));
    }

    /** Used 150 where 100 were planned, but for most of it there is no price yet: it is counted at the average of what has one. */
    public function test_the_director_is_told_that_the_plan_is_passed_although_some_goods_have_no_price(): void
    {
        $line = $this->line('1', '100', more: ['purchase_price' => '10', 'labor_price' => '0', 'sale_price' => '20']);
        foreach ([['20', '10'], ['130', null]] as [$some, $price]) {
            $this->bring($line, $some, $price);
            $this->move($line, 'ver', $some)->assertSessionHasNoErrors();
        }
        $this->approve($this->reported([[$line, '100']], [[$line, '150']]))->assertSessionHasNoErrors();
        $cost = (new ProjectMoney($this->project))->cost();
        $this->assertSame('1500.00', (string) $cost);
        $this->assertTrue(Overspent::atMost([$this->project->id])[$this->project->id]->isGreaterThanOrEqualTo($cost), 'the sum that can only be too large is too small');
        Notices::overspent();
        $this->assertSame(1, DB::table('notifications')->where('type', 'cost')->where('notifiable_id', $this->people['director']->id)->count());
    }

    public function test_costs_until_a_day_are_not_called_the_costs_of_that_day(): void
    {
        $this->travelTo('2026-12-10 10:00');
        $this->spend('100');
        $this->travelTo('2026-12-23 10:00');
        $this->spend('7');
        $this->switchTo('director');
        $top = function (array $chosen): string {
            $said = $this->said($this->get(route('summary.print', ['xercler', 'layihe' => $this->project->id, ...$chosen]))->assertOk());

            return mb_substr($said, mb_strpos($said, 'Bütün xərclər'), 40);
        };
        // From the beginning until the 23rd: 107,00. It must not read like the costs of the 23rd, which are 7,00.
        $this->assertStringContainsString('Bütün xərclər Başlanğıcdan 23.12.2026', $top(['son' => '2026-12-23']));
        $this->assertStringContainsString('Bütün xərclər 23.12.2026 – 23.12.2026', $top(['bas' => '2026-12-23', 'son' => '2026-12-23']));
    }

    /** Two masters on one line, for an invoice with installation. @return array{Deal, Deal, EstimateLine} */
    private function twoMasters(): array
    {
        $this->travelTo('2026-11-02 10:00');
        $line = $this->line('1', '500', more: ['purchase_price' => '10', 'labor_price' => '8']);
        $elshen = $this->deal('Elşən', 'volume', null, $line);
        $rauf = $this->deal('Rauf', 'volume', '6', $line, ['job' => (string) $elshen->id]);

        return [$elshen, $rauf, $line];
    }

    private function closing(Deal $deal, string $day): string
    {
        $found = Statement::ofPerformer($deal->performer_id, [$this->project->id])->within(null, $day)[$this->project->id] ?? null;

        return ($found->closing ?? '0.00').(($found->unknown ?? 0) ? ' natamam' : '');
    }

    /** His own month was "natamam" and gets its sum. The other one had no such mark. */
    public function test_a_price_written_late_does_not_change_the_month_of_another_master(): void
    {
        [$elshen, $rauf, $line] = $this->twoMasters();
        $this->travelTo('2026-11-10 10:00');
        $this->bring($line, '10', '14');
        $row = $this->invoice([[$line, '10', '14']])->lines()->sole();
        $this->divide($row, '60', '10')->assertSessionHasNoErrors();
        $this->accepted($line, '20', [$elshen->id => '10', $rauf->id => '10']);
        $this->sameWork($elshen, $row, 'same')->assertSessionHasNoErrors();
        $this->sameWork($rauf, $row, 'same')->assertSessionHasNoErrors();
        $this->travelTo('2026-12-02 10:00');
        [$his, $other] = [$this->closing($rauf, '2026-11-30'), $this->closing($elshen, '2026-11-30')];
        $this->assertStringNotContainsString('natamam', $his);
        // The price of Elşən is written after November was settled.
        $this->travelTo('2026-12-20 10:00');
        $this->price($elshen, '8', '2026-11-02')->assertSessionHasNoErrors();
        $this->assertSame($his, $this->closing($rauf, '2026-11-30'));
        $this->assertSame(['0.00 natamam', '80.00'], [$other, $this->closing($elshen, '2026-11-30')]);
        // From the day of the price on both of them share the 60 of the invoice, as on every page.
        $wages = new Wages([$this->project->id]);
        foreach ([$elshen, $rauf] as $deal) {
            $this->assertSame((string) collect($wages->debts)->firstWhere('performer', $deal->performer_id)->debt, $this->closing($deal, '2026-12-20'));
        }
        $this->assertNotSame($his, $this->closing($rauf, '2026-12-20'));
    }

    public function test_the_statement_names_only_the_invoices_that_took_something_from_him(): void
    {
        [, $rauf, $line] = $this->twoMasters();
        $this->travelTo('2026-11-10 10:00');
        $this->accepted($line, '20', [$rauf->id => '20']);
        $package = function (string $number, string $answer) use ($line, $rauf): void {
            $this->bring($line, '10', '14');
            $row = $this->invoice([[$line, '10', '14']], ['number' => $number])->lines()->sole();
            $this->divide($row, '40', '10')->assertSessionHasNoErrors();
            $this->sameWork($rauf, $row, $answer)->assertSessionHasNoErrors();
        };
        $package('AA-1', 'same');
        $package('BB-2', 'other');
        $november = fn () => $this->said($this->switchTo('director')->get(route('summary.print', ['hesablasma', 'kim' => "u{$rauf->performer_id}", 'bas' => '2026-11-01', 'son' => '2026-11-30']))->assertOk());
        $this->travelTo('2026-12-02 10:00');
        $first = $november();
        $this->assertStringContainsString('Təchizatçının invoysundadır: AA-1', $first);
        // Another work, says the manager: nothing was taken off because of it.
        $this->assertStringNotContainsString('BB-2', $first);
    }

    public function test_the_signed_november_does_not_name_an_invoice_of_december(): void
    {
        [, $rauf, $line] = $this->twoMasters();
        $this->travelTo('2026-11-10 10:00');
        $this->accepted($line, '20', [$rauf->id => '20']);
        $package = function (string $number, string $answer) use ($line, $rauf): void {
            $this->bring($line, '10', '14');
            $row = $this->invoice([[$line, '10', '14']], ['number' => $number])->lines()->sole();
            $this->divide($row, '40', '10')->assertSessionHasNoErrors();
            $this->sameWork($rauf, $row, $answer)->assertSessionHasNoErrors();
        };
        $package('AA-1', 'same');
        $november = fn () => $this->said($this->switchTo('director')->get(route('summary.print', ['hesablasma', 'kim' => "u{$rauf->performer_id}", 'bas' => '2026-11-01', 'son' => '2026-11-30']))->assertOk());
        $this->travelTo('2026-12-02 10:00');
        $signed = $november();
        $package('CC-3', 'same');
        $this->assertSame($signed, $november());
    }

    /** Nobody has written what he gets. Until then a month, a building or he himself alone must not look as if it were complete. */
    public function test_pay_without_a_price_is_named_whatever_is_chosen(): void
    {
        $line = $this->line('1', '100');
        $deal = $this->deal('Elşən', 'volume', null, $line);
        $this->accepted($line, '40', [$deal->id => '40']);
        $this->spend('100');
        $all = ['dovr' => 'butun'];
        foreach ([[$all, '100,00'], [['bas' => '2026-12-01', 'son' => '2026-12-23'], '100,00'], [[...$all, 'nov' => 'is'], '100,00'], [[...$all, 'usta' => $deal->performer_id], '0,00'], [[...$all, 'movqe' => $line->ref()], '0,00'], [[...$all, 'bina' => 'B01'], null]] as [$of, $sum]) {
            $page = $this->said($this->switchTo('director')->get(route('summary.costs', ['layihe' => $this->project->id, ...$of]))->assertOk());
            $this->assertStringContainsString('Natamam hesab, çünki', $page, json_encode($of));
            $sum && $this->assertStringContainsString("Cəmi, AZN {$sum}", str_replace("\u{A0}", ' ', $page), json_encode($of));
        }
        // In the list it stands with the others, and says that its sum is not known.
        $row = $this->said($this->get(route('summary.costs', ['layihe' => $this->project->id, ...$all, 'nov' => 'is']))->assertOk());
        $this->assertMatchesRegularExpression('/Hesablama № \d+ 23\.12\.2026 Elşən \S+ [^\d]* məlum deyil/u', $row);
        // Whoever may not know what he earns finds one sum with the same mark.
        $this->assertStringContainsString('Natamam hesab, çünki', $this->said($this->switchTo('pricer')->get(route('summary.costs', ['layihe' => $this->project->id, 'bas' => '2026-12-01', 'son' => '2026-12-23']))->assertOk()->assertDontSee('Elşən')->assertDontSee('nov=is')));
        $this->price($deal, '8', '2026-12-01')->assertSessionHasNoErrors();
        $this->assertStringNotContainsString('Natamam hesab', $this->said($this->switchTo('director')->get(route('summary.costs', ['layihe' => $this->project->id, ...$all, 'usta' => $deal->performer_id]))->assertOk()->assertSee('320,00')));
    }

    /** An administrator with the right to purchase prices reads why a sum is not all of it, but has no way to the stock. */
    public function test_a_reason_leads_only_where_the_reader_may_go(): void
    {
        $line = $this->line('1', '100', more: ['purchase_price' => '10', 'name' => 'Kərpic']);
        $this->bring($line, '50', null);
        $this->move($line, 'ver', '30')->assertSessionHasNoErrors();
        $this->approve($this->reported([[$line, '30']], [[$line, '30']]))->assertSessionHasNoErrors();
        $admin = $this->person('admin with prices', [Role::Admin], true);
        $this->project->members()->attach($admin);
        foreach (['admin' => $admin, 'director' => $this->people['director']] as $name => $who) {
            foreach ([route('projects.result', $this->project->id), route('summary.plan', ['layihe' => $this->project->id]), route('summary.costs', ['layihe' => $this->project->id, 'dovr' => 'butun'])] as $url) {
                $page = $this->switchTo($who)->get($url)->assertOk()->getContent();
                $this->assertSame(1, preg_match('/<div class="note warning"[^>]*>Natamam hesab, çünki:(.*?)<\/ul>/s', $page, $found), "{$name} {$url}");
                $this->assertStringContainsString('Kərpic (B01-001)', $this->said($found[1]));
                preg_match_all('/href="([^"]+)"/', $found[1], $links);
                $name === 'director' && $this->assertNotSame([], $links[1]);
                foreach ($links[1] as $link) {
                    $this->get(html_entity_decode($link))->assertOk();
                }
            }
        }
    }

    /** The cells of the first row that has this name, as they are read on the page. @return array<string, string> */
    private function cells(string $name): array
    {
        $page = $this->switchTo('director')->get(route('summary.plan', ['layihe' => $this->project->id]))->assertOk()->getContent();
        $this->assertSame(1, preg_match('/<tr[^>]*>(?:(?!<\/tr>).)*?'.preg_quote($name, '/').'.*?<\/tr>/su', $page, $row), $name);
        preg_match_all('/<td[^>]*data-l="([^"]+)"[^>]*>(.*?)<\/td>/su', $row[0], $found);

        return array_combine($found[1], array_map(fn (string $cell) => trim(preg_replace('/\s+/u', ' ', strip_tags($cell))), $found[2]));
    }

    /** Whether a price is missing of goods or of work, the difference and the result are no more complete than the cost they follow from. */
    public function test_whatever_follows_from_an_unknown_price_says_so(): void
    {
        $line = $this->line('1', '100', more: ['name' => 'Kərpic', 'purchase_price' => '10', 'labor_price' => '5', 'sale_price' => '30']);
        $work = $this->line('2', '100', more: ['name' => 'Suvaq', 'kind' => 'work', 'purchase_price' => null, 'labor_price' => '8', 'sale_price' => '12']);
        $this->bring($line, '50', null);
        $this->move($line, 'ver', '50')->assertSessionHasNoErrors();
        $deal = $this->deal('Elşən', 'volume', null, $work);
        $this->approve($this->reported([[$line, '50'], [$work, '40', [$deal->id => '40']]], [[$line, '50']]))->assertSessionHasNoErrors();
        $of = fn (string $name) => array_values(array_intersect_key($this->cells($name), ['Faktiki' => 1, 'Fərq' => 1, 'Görülən işin nəticəsi' => 1]));
        $this->assertSame(['0,00 natamam', '750,00 natamam', '1 500,00 natamam'], $of('Kərpic'));
        $this->assertSame(['0,00 natamam', '320,00 natamam', '480,00 natamam'], $of('Suvaq'));
        $page = fn () => str_replace("\u{A0}", ' ', $this->said($this->get(route('summary.plan', ['layihe' => $this->project->id]))->assertOk()));
        foreach (['Mövqelər üzrə faktiki 0,00 natamam', 'Fərq 1 070,00 natamam', 'Görülən işin nəticəsi 1 980,00 natamam', 'Natamam: 2 mövqedə materialın və ya işin qiyməti məlum deyil.'] as $said) {
            $this->assertStringContainsString($said, $page());
        }
        // The same on paper, where the sums are the last row, and in Excel, where a number stays a number.
        $paper = str_replace("\u{A0}", ' ', $this->said($this->get(route('summary.print', ['plan-fakt', 'layihe' => $this->project->id]))->assertOk()));
        $this->assertStringContainsString('0,00 natamam 1 070,00 natamam 1 980,00 1 980,00 natamam', $paper);
        $rows = $this->rowsOf($this->get(route('summary.excel', ['plan-fakt', 'layihe' => $this->project->id]))->assertOk());
        $this->assertSame(['natamam', 'natamam', 'natamam'], array_map(fn (string $name) => $this->noteOf($rows, $name), ['Kərpic', 'Suvaq', 'Smeta mövqeləri, cəmi']));

        $this->price($deal, '7', '2026-12-01')->assertSessionHasNoErrors();
        $this->invoice([[$line, '50', '14']]);
        $this->assertSame(['700,00', '50,00', '800,00'], $of('Kərpic'));
        $this->assertSame(['280,00', '40,00', '200,00'], $of('Suvaq'));
        $this->assertStringNotContainsStringIgnoringCase('natamam', $page());
        // Goods and their installation at one price: how much of it is the work is not known, but nothing is missing.
        $this->divide($this->invoice([[$line, '10', '14']], ['number' => 'BB-2'])->lines()->sole(), null)->assertSessionHasNoErrors();
        $this->assertStringNotContainsStringIgnoringCase('natamam', $page());
    }

    /** A sum of what has a price is not the sum of everything. */
    public function test_the_sum_of_outside_materials_says_that_a_price_is_missing(): void
    {
        $line = $this->line('1', '100');
        $make = fn (string $name) => tap(ExtraMaterial::forceCreate(['project_id' => $this->project->id, 'site_id' => $line->site_id, 'name' => $name, 'unit' => 'ədəd', 'reason' => 'Çertyojda var', 'user_id' => $this->people['foreman']->id, 'approved_at' => now()]))->load('project', 'site');
        [$valve, $cable] = [$make('Ventil'), $make('Kabel')];
        $this->receive($this->ordered($valve, '20', '5'), '20');
        $this->receive($this->ordered($cable, '30', null), '30');
        foreach ([[$valve, '9'], [$cable, '30']] as $ago => [$item, $used]) {
            $this->move($item, 'ver', $used)->assertSessionHasNoErrors();
            $this->approve($this->reported([[$line, '1']], [[$item, $used]], $ago))->assertSessionHasNoErrors();
        }
        $said = fn (string $route, array $of = []) => str_replace("\u{A0}", ' ', $this->said($this->switchTo('director')->get(route($route, $of))->assertOk()));
        $list = $said('extras', [$this->project->id]);
        foreach (['Smetadan kənar material, AZN 45,00 natamam', 'Smetada yoxdur: 2 45,00 natamam', 'Natamam: 1 materialın alış qiyməti məlum deyil.'] as $words) {
            $this->assertStringContainsString($words, $list);
        }
        $this->assertStringContainsString('Smetadan kənar material 45,00 natamam', $said('summary.plan', ['layihe' => $this->project->id]));
        $rows = $this->rowsOf($this->get(route('extras.excel', $this->project->id))->assertOk());
        $this->assertSame('natamam', $this->noteOf($rows, 'Smetada yoxdur: 2'));
        $this->invoice([[$cable, '30', '2']]);
        $this->assertStringContainsString('Smetadan kənar material, AZN 105,00', $list = $said('extras', [$this->project->id]));
        $this->assertStringNotContainsStringIgnoringCase('natamam', $list);
    }

    /** Approval has cut both days at the 100 of the estimate. */
    public function test_the_customer_reads_as_much_of_a_day_as_he_has_agreed_to(): void
    {
        $line = $this->line('1', '100');
        $other = $this->line('2', '10', more: ['name' => 'Suvaq']);
        $this->openReports();
        foreach ([[3, [[$line, '80'], [$other, '4']]], [2, [[$line, '40']]], [1, [[$line, '30'], [$other, '5']]]] as [$ago, $works]) {
            $this->approve($reports[] = $this->reported($works, daysAgo: $ago))->assertSessionHasNoErrors();
            $this->noteLater(end($reports)->refresh(), true, null);
        }
        $volumes = function (): array {
            preg_match_all('/(Dam örtüyü|Suvaq) ([\d,]+) m²/u', $this->customerReads(), $found);

            return $found[2];
        };
        // The newest day first. On that one nothing of the roof was in the estimate.
        $this->assertSame(['5', '20', '80', '4'], $volumes());
        // He agrees to 30 more.
        DB::table('estimate_lines')->where('id', $line->id)->update(['quantity' => '130']);
        $this->assertSame(['10', '5', '40', '80', '4'], $volumes());
        // The first day was measured wrong.
        $this->switchTo('foreman')->post(route('reports.correct', $reports[0]->id), ['reason' => 'Səhv ölçülüb'])->assertSessionHasNoErrors();
        $new = DailyReport::where('corrects_id', $reports[0]->id)->sole();
        $this->fill($new, [[$line, '50'], [$other, '4']]);
        $this->post(route('reports.send', $new->id))->assertSessionHasNoErrors();
        $this->told($new->refresh(), true, null);
        $this->assertSame(['30', '5', '40', '50', '4'], $volumes());
        // The line is not in the estimate any more: what he has read he goes on reading.
        DB::table('estimate_lines')->where('id', $line->id)->update(['removed_in' => 2]);
        $this->assertSame(['5', '20', '50', '4'], $volumes());
    }

    /** Two bags at 3,3333 are 6,67. The first one alone costs 3,33, and of both together one building has 3,34, although it may have used nothing since. */
    public function test_buildings_and_months_are_the_whole_to_the_last_qepik(): void
    {
        $walls = array_map(fn (string $code) => $this->line('9', '1000', $code, ['name' => 'Hörgü', 'kind' => 'work', 'unit' => 'm³']), ['B01' => 'B01', 'B02' => 'B02']);
        $sum = fn (EstimateLine $cement, ?string $code, ?string $from, ?string $until) => (new Costs([$this->project->id], new Sums([$this->project->id]), from: $from, until: $until, site: $code === null ? null : $this->project->sites->firstWhere('code', $code), items: ['lines' => [$cement->id], 'extras' => []]))->total();
        foreach ([['B01', 'B02'], ['B02', 'B01']] as $try => $order) {
            $this->travelTo('2026-11-02 10:00');
            $cement = $this->line((string) (5 + $try), '1000', 'UM', ['kind' => 'material', 'name' => "Sement {$try}", 'unit' => 'kisə', 'purchase_price' => '3.3333']);
            $this->project = $this->project->fresh();
            $sites = $this->project->sites()->pluck('id', 'code');
            $this->bring($cement, '2', '3.3333');
            foreach (["2026-11-1{$try}", "2026-12-1{$try}"] as $at => $day) {
                $this->travelTo("{$day} 10:00");
                $this->move($cement, 'ver', '1', ['for_site_id' => $sites[$order[$at]]])->assertSessionHasNoErrors();
                $this->fill($report = $this->report('foreman', $order[$at]), [[$walls[$order[$at]], '1']], [[$cement, '1']]);
                $this->post(route('reports.send', $report->id))->assertSessionHasNoErrors();
                $this->approve($report->refresh())->assertSessionHasNoErrors();
            }
            $months = [['2026-11-01', '2026-11-30'], ['2026-12-01', '2026-12-31']];
            foreach ([...$months, [null, null]] as $month) {
                $this->assertSame((string) $sum($cement, null, ...$month), (string) $sum($cement, 'B01', ...$month)->plus($sum($cement, 'B02', ...$month)), "{$order[0]} first, {$month[0]}");
            }
            foreach (['B01', 'B02'] as $code) {
                $this->assertSame((string) $sum($cement, $code, null, null), (string) $sum($cement, $code, ...$months[0])->plus($sum($cement, $code, ...$months[1])), "{$order[0]} first, {$code}");
            }
        }
        // Of the second cement B02 has used nothing in December, and the page says why there is something all the same.
        $page = $this->said($this->switchTo('director')->get(route('summary.costs', ['layihe' => $this->project->id, 'bina' => 'B02', 'bas' => '2026-12-01', 'son' => '2026-12-31', 'nov' => 'material']))->assertOk());
        $this->assertSame(1, substr_count($page, 'yuvarlaqlaşdırma'));
        $this->assertStringContainsString('0,01 yuvarlaqlaşdırma', $page);
    }

    /** The later day was approved first, and so the earlier one was cut. */
    public function test_all_days_together_never_show_the_customer_more_than_the_estimate(): void
    {
        $line = $this->line('1', '100');
        $this->openReports();
        [$early, $late] = [$this->reported([[$line, '60']], daysAgo: 3), $this->reported([[$line, '60']], daysAgo: 1)];
        foreach ([$late, $early] as $report) {
            $this->approve($report)->assertSessionHasNoErrors();
            $this->noteLater($report->refresh(), true, null);
            $this->travel(1)->minutes();
        }
        $volumes = function (): array {
            preg_match_all('/Dam örtüyü ([\d,]+) m²/u', $this->customerReads(), $found);

            return $found[1];
        };
        $this->assertSame(['60', '40'], $volumes());
        // Two more days, both beyond the estimate, and he agrees to 50 more: first to what was approved first, whatever day it was.
        foreach ([2, 4] as $ago) {
            $this->approve($report = $this->reported([[$line, '20']], daysAgo: $ago))->assertSessionHasNoErrors();
            $this->noteLater($report->refresh(), true, null);
            $this->travel(1)->minutes();
        }
        $this->assertSame(['60', '40'], $volumes());
        DB::table('estimate_lines')->where('id', $line->id)->update(['quantity' => '150']);
        $this->assertSame(['60', '20', '60', '10'], $volumes());
    }

    /** Until it is closed, the work without a price is expected as "Görülüb, hələ hesablanmayıb". Then there is no such part any more. */
    public function test_a_closed_project_says_that_work_without_a_price_is_missing_in_the_result(): void
    {
        $line = $this->line('1', '100', more: ['kind' => 'work', 'purchase_price' => null, 'labor_price' => '5', 'sale_price' => '20']);
        $deal = $this->deal('Elşən', 'volume', null, $line);
        $this->approve($this->reported([[$line, '100', [$deal->id => '100']]]))->assertSessionHasNoErrors();
        $result = function (): string {
            $page = $this->said($this->switchTo('director')->get(route('projects.result', $this->project->id))->assertOk());

            return str_replace("\u{A0}", ' ', mb_substr($page, mb_strrpos($page, 'Gözlənilən nəticə'), 40));
        };
        $this->assertStringStartsWith('Gözlənilən nəticə 1 500,00', $result());
        $this->assertStringNotContainsString('natamam', $result());
        $this->handOver()->assertSessionHas('success');
        $this->assertStringStartsWith('Gözlənilən nəticə 1 500,00', $result());
        $this->closeProject()->assertSessionHas('success');
        $this->assertStringStartsWith('Gözlənilən nəticə natamam 2 000,00', $result());
    }

    /** @return list<array<string, mixed>> what an Excel book has, row by row and column by column */
    private function rowsOf(TestResponse $answer): array
    {
        file_put_contents($path = $this->tempFile(), $answer->streamedContent());

        return array_values(IOFactory::load($path)->getActiveSheet()->toArray(null, false, false, true));
    }

    /** What stands in "Qeyd" beside the row with this name. */
    private function noteOf(array $rows, string $name): string
    {
        $head = array_values(array_filter($rows, fn (array $row) => in_array('Qeyd', $row, true)))[0];
        $row = array_values(array_filter($rows, fn (array $row) => in_array($name, $row, true)))[0];

        return (string) $row[array_search('Qeyd', $head, true)];
    }

    /** General material: the first building has used 60 in November, the second one 10 in December, 10,00 each. */
    public function test_a_building_does_not_pay_in_december_for_what_another_one_used_in_november(): void
    {
        $this->travelTo('2026-11-02 10:00');
        $cement = $this->line('1', '1000', 'UM', ['kind' => 'material', 'name' => 'Sement', 'unit' => 'kisə', 'purchase_price' => '10']);
        $walls = array_map(fn (string $code) => $this->line('9', '1000', $code, ['name' => 'Hörgü', 'kind' => 'work', 'unit' => 'm³']), ['B01' => 'B01', 'B02' => 'B02']);
        $this->project = $this->project->fresh();
        $sites = $this->project->sites()->pluck('id', 'code');
        $this->bring($cement, '100', '10');
        $day = function (string $code, string $quantity) use ($cement, $walls, $sites): void {
            $this->move($cement, 'ver', $quantity, ['for_site_id' => $sites[$code]])->assertSessionHasNoErrors();
            $this->fill($report = $this->report('foreman', $code), [[$walls[$code], '1']], [[$cement, $quantity]]);
            $this->post(route('reports.send', $report->id))->assertSessionHasNoErrors();
            $this->approve($report->refresh())->assertSessionHasNoErrors();
        };
        $this->travelTo('2026-11-10 10:00');
        $day('B01', '60');
        $this->travelTo('2026-12-10 10:00');
        $day('B02', '10');
        $this->switchTo('director');
        $sum = fn (?string $code) => preg_match('/Cəmi, AZN ([\d ]+,\d\d)/u', str_replace("\u{A0}", ' ', $this->said($this->get(route('summary.costs', ['layihe' => $this->project->id, 'bas' => '2026-12-01', 'son' => '2026-12-31', ...$code ? ['bina' => $code] : []]))->assertOk())), $found) ? $found[1] : 'nothing';
        // In December the whole project has used up 10 of it, and all of them in the second building.
        $this->assertSame(['all' => '100,00', 'B01' => 'nothing', 'B02' => '100,00'], ['all' => $sum(null), 'B01' => $sum('B01'), 'B02' => $sum('B02')]);
    }
}
