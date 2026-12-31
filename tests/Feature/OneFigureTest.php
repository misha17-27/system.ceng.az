<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\ExpenseCategory;
use App\Models\ExtraMaterial;
use App\Support\Control\Cabinet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\AsksAssistant;
use Tests\BuildsProject;
use Tests\TestCase;

/** One figure is the same on whatever page it stands, in Excel, on paper and with the assistant. The numbers are those of the check of step 22. */
class OneFigureTest extends TestCase
{
    use AsksAssistant, BuildsProject, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:00');
        $this->buildProject();
    }

    private function signed(string $amount): void
    {
        Contract::forceCreate(['project_id' => $this->project->id, ...$this->contractForm(), 'amount' => $amount, 'estimate_amount' => $amount, 'budget' => '0', 'unpriced' => 0, 'user_id' => $this->people['director']->id]);
    }

    /** All numbers of a report in Excel, one after the other. */
    private function excel(string $report, array $chosen): string
    {
        file_put_contents($path = $this->tempFile(), $this->get(route('summary.excel', [$report, ...$chosen]))->assertOk()->streamedContent());

        return implode(' ', array_map(strval(...), array_filter(array_merge(...IOFactory::load($path)->getActiveSheet()->toArray(null, false, false)), filled(...))));
    }

    /** @param array<string, array> $pages by route: what follows it in the address, and the texts that stand there */
    private function assertEverywhere(string $who, array $pages): void
    {
        foreach ($pages as $route => [$of, $texts]) {
            $said = $this->said($this->switchTo($who)->get(route($route, $of))->assertOk());
            foreach ($texts as $text) {
                $this->assertStringContainsString($text, $said, "{$who}: {$route}");
            }
        }
    }

    public function test_the_contract_and_what_is_still_to_come(): void
    {
        [$id, $bank] = [$this->project->id, $this->account()];
        $this->allow('director', 'manager', 'finance', 'foreman');
        $this->signed('200000');
        $this->income($bank, '20000');
        $this->income($bank, '15000');
        $this->assertEverywhere('director', ['projects.show' => [[$id], ['200 000,00', '165 000,00']], 'panel' => [[], ['200 000,00', '165 000,00']]]);
        DB::table('changes')->insert(['project_id' => $id, 'number' => 1, 'status' => 'approved', 'what' => 'Əlavə iş', 'asked_by' => 'phone', 'amount' => '1000', 'days' => 0, 'decided_at' => now(), 'user_id' => $this->people['manager']->id, 'form_key' => $this->key()]);
        $both = ['201 000,00', '166 000,00'];
        $pages = ['contracts.show' => [[$id], $both], 'projects.show' => [[$id], $both], 'customers.edit' => [[$this->project->customer_id], $both], 'summary.customers' => [[], $both], 'summary.print' => [['sifarisciler', 'layihe' => $id], $both]];
        $this->assertEverywhere('director', ['panel' => [[], $both], ...$pages]);
        $this->assertEverywhere('manager', $pages);
        $excel = $this->excel('sifarisciler', []);
        $this->assertStringContainsString('201000', $excel);
        $this->assertStringContainsString('166000', $excel);
        // Whoever does not know what the company pays knows what the customer has paid.
        foreach (['director', 'manager', 'finance'] as $who) {
            $answer = $this->asks($who, 'project');
            $this->assertStringContainsString('201 000,00 AZN', $answer, $who);
            $this->assertStringContainsString('Sifarişçidən gəlib: 35 000,00 AZN, müqavilə üzrə qalan məbləğ 166 000,00 AZN', $answer, $who);
        }
        $this->assertStringNotContainsString('166 000,00', $this->asks('foreman', 'project'));
        $page = route('cabinet.files', $id);
        $mark = $this->switchTo('manager')->versionOf($page);
        $this->post(route('cabinet.sections', $id), ['sections' => ['odenisler'], 'version' => $mark])->assertSessionHas('success');
        $this->assertEverywhere('customer', [Cabinet::PAGES['odenisler'] => [[$id], $both]]);
        // More has come than was signed: then the other figure stands everywhere.
        $this->income($bank, '176000');
        $this->assertEverywhere('director', array_map(fn (array $page) => [$page[0], ['211 000,00', '10 000,00']], ['panel' => [[]], ...array_diff_key($pages, ['contracts.show' => 1])]));
        $this->assertEverywhere('customer', [Cabinet::PAGES['odenisler'] => [[$id], ['Artıq ödəniş', '10 000,00']]]);
        $this->assertStringContainsString('Sifarişçidən gəlib: 211 000,00 AZN, artıq ödəniş 10 000,00 AZN', $this->asks('director', 'project'));
    }

    /** 6 000 on the lines, 1 000 for transport, 1 500 for a guard, 500 for material outside the estimate, 1 000 on a line that is not there any more. */
    public function test_what_the_project_has_cost(): void
    {
        $id = $this->project->id;
        $this->allow('director', 'manager', 'pricer');
        $work = ['kind' => 'work', 'purchase_price' => null, 'labor_price' => '8', 'sale_price' => '10'];
        [$line, $gone] = [$this->line('1', '1000', more: $work), $this->line('2', '1000', more: ['name' => 'Köhnə divar', ...$work])];
        $this->signed('20000');
        foreach ([['6000', $line, 'İş haqqı'], ['1000', null, 'Nəqliyyat'], ['1000', $gone, 'İş haqqı']] as [$amount, $on, $category]) {
            $expense = $this->spend($amount, ['category_id' => ExpenseCategory::where('name', $category)->value('id')]);
            DB::table('expenses')->where('id', $expense->id)->update(['estimate_line_id' => $on?->id]);
        }
        $this->accrue($this->deal('Elşən', 'fixed', '1500', null, ['title' => 'Qarovul']), who: 'director');
        $extra = ExtraMaterial::forceCreate(['project_id' => $id, 'site_id' => $line->site_id, 'name' => 'Vint', 'unit' => 'm²', 'reason' => 'Lazımdır', 'user_id' => $this->people['pricer']->id, 'approved_at' => now()]);
        $this->bring($extra, '50', '10');
        $this->useOnSite($extra, '50');
        DB::table('estimate_lines')->where('id', $gone->id)->update(['removed_in' => 2]);
        $cost = '10 000,00';
        $all = ['layihe' => $id, 'dovr' => 'butun'];
        $pages = ['projects.show' => [[$id], ["Faktiki maya dəyəri {$cost}"]], 'projects.result' => [[$id], ["Faktiki maya dəyəri −{$cost}"]], 'summary.plan' => [['layihe' => $id], [$cost]], 'summary.costs' => [$all, ["Cəmi, AZN {$cost}"]]];
        $this->assertEverywhere('director', ['panel' => [[], [$cost]], ...$pages]);
        $this->assertEverywhere('pricer', $pages);
        $this->switchTo('director');
        foreach (['plan-fakt' => ['layihe' => $id], 'xercler' => $all] as $report => $chosen) {
            $this->assertStringContainsString($cost, $this->said($this->get(route('summary.print', [$report, ...$chosen]))->assertOk()), $report);
            $this->assertMatchesRegularExpression('/\b10000\b/', $this->excel($report, $chosen), $report);
        }
        // 20 000 are signed, 10 000 are spent. The work of the line that is left costs 8 000, and 6 000 of them stand there already; the pay without a line may be for it, too.
        $this->assertSame(1, preg_match('/Gözlənilən nəticə ([\d ]+,\d\d)/u', $this->said($this->get(route('projects.result', $id))), $found));
        $this->assertStringContainsString("Gözlənilən nəticə {$found[1]} AZN", $this->said($this->get(route('projects.show', $id))));
        $this->assertStringContainsString($found[1], $this->said($this->get(route('panel'))));
        foreach (['director', 'pricer'] as $who) {
            $answer = $this->asks($who, 'project');
            $this->assertStringContainsString("Faktiki: maya dəyəri {$cost} AZN", $answer, $who);
            $this->assertStringContainsString("Gözlənilən nəticə: {$found[1]} AZN", $answer, $who);
        }
        $this->assertStringNotContainsString('Gözlənilən nəticə', $this->asks('manager', 'project'));
    }
}
