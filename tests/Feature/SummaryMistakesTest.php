<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\DailyReport;
use App\Models\Deal;
use App\Models\EstimateLine;
use App\Support\Control\Cabinet;
use App\Support\Money\ProjectMoney;
use App\Support\Money\Wages;
use App\Support\Notices;
use App\Support\Role;
use App\Support\Summary\Overspent;
use App\Support\Summary\Statement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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
