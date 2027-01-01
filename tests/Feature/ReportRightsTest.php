<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\BuildsProject;
use Tests\TestCase;

/** What somebody may not know he finds in no report, neither on the page nor in Excel nor on paper, and he cannot count it out of the rest. */
class ReportRightsTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

    /** Prices of the material and of the work, the material used and left, the cost, the planned cost of what is done and its result, as a page writes them and as Excel does. */
    private const COSTS = ['17,35', '17.35', '6,47', '6.47', '1 041,00', '1041', '694,00', '694', '1 352,77', '1352.77', '1 429,20', '1429.2', '447,23', '447.23'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:00');
        $this->buildProject();
        $line = $this->line('1', '100', more: ['purchase_price' => '17.35', 'labor_price' => '6.47', 'sale_price' => '30']);
        $this->receive($this->ordered($line, '100', '17.35'), '100');
        $this->invoice([[$line, '100', '17.35']]);
        $this->useOnSite($line, '60');
        $this->approve($this->reported([[$line, '60']]), 'director')->assertSessionHasNoErrors();
        $this->accrue($this->deal('Elşən', 'fixed', '311.77', $line), who: 'director');
        $this->accrue($this->deal('Rauf', 'fixed', '88.23', null, ['title' => 'Qarovul']), who: 'director');
    }

    /** The page, the paper and Excel of a report. The mark of a form is left out: among forty chance letters and digits there may be any sum. @return array<string, string> */
    private function all(string $who, string $report, string $route, array $chosen): array
    {
        $page = $this->switchTo($who)->get(route("summary.{$route}", $chosen))->assertOk()->getContent();
        file_put_contents($path = $this->tempFile(), $this->get(route('summary.excel', [$report, ...$chosen]))->assertOk()->streamedContent());
        $cells = array_merge(...IOFactory::load($path)->getActiveSheet()->toArray(null, false, false));
        $read = fn (string $html) => str_replace("\u{A0}", ' ', preg_replace('/(?<=name="_token" value=")\w+/', '', $html));

        return ['page' => $read($page), 'paper' => $read($this->get(route('summary.print', [$report, ...$chosen]))->assertOk()->getContent()), 'Excel' => implode(' | ', array_filter($cells, filled(...)))];
    }

    public function test_without_the_tick_there_is_no_cost(): void
    {
        $id = $this->project->id;
        foreach (['manager', 'estimator', 'finance'] as $who) {
            foreach ($this->all($who, 'plan-fakt', 'plan', ['layihe' => $id]) as $where => $text) {
                $this->assertMatchesRegularExpression('/1 800,00|\b1800\b/', $text, "{$who}: {$where}");
                foreach (self::COSTS as $secret) {
                    $this->assertStringNotContainsString($secret, $text, "{$who}, {$where}: {$secret}");
                }
                foreach (['Faktiki', 'Fərq', 'nəticə', 'Artıq xərc', 'Alış', 'alış'] as $word) {
                    $this->assertStringNotContainsString($word, $text, "{$who}, {$where}: {$word}");
                }
            }
            $this->get(route('summary.costs', ['layihe' => $id]))->assertForbidden();
            $this->get(route('summary.excel', ['xercler', 'layihe' => $id]))->assertForbidden();
            $this->get(route('summary.print', ['xercler', 'layihe' => $id]))->assertForbidden();
            $this->get(route('projects.result', $id))->assertForbidden();
            $page = str_replace("\u{A0}", ' ', $this->get(route('projects.show', $id))->assertOk()->getContent());
            foreach (['1 041,00', '1 352,77', '1 441,00', '694,00', 'Gözlənilən nəticə', 'maya dəyəri'] as $secret) {
                $this->assertStringNotContainsString($secret, $page, "{$who}: {$secret}");
            }
        }
        $all = $this->all('director', 'plan-fakt', 'plan', ['layihe' => $id]);
        $this->assertStringContainsString('1 429,20', $all['page']);
        $this->assertStringContainsString('1352.77', $all['Excel']);
    }

    /** The buyer sees what suppliers are owed. That there is more, he is told, and not how much. */
    public function test_whoever_sees_a_part_gets_no_sum_of_all(): void
    {
        foreach ($this->all('buyer', 'hesablasma', 'statement', []) as $where => $text) {
            $this->assertStringContainsString('Metal MMC', $text, $where);
            $this->assertStringContainsString('Bəzi məbləğlər sizə bağlıdır', $text, $where);
            foreach (['Elşən', 'Rauf', '311,77', '311.77', '400,00', '2 135,00', '2135', 'Cəmi'] as $secret) {
                $this->assertStringNotContainsString($secret, $text, "{$where}: {$secret}");
            }
        }
        $performer = \App\Models\Performer::where('name', 'Elşən')->value('id');
        $said = $this->said($this->get(route('summary.statement', ['kim' => "u{$performer}"]))->assertOk());
        $this->assertStringNotContainsString('Elşən', $said);
        $this->assertStringNotContainsString('311,77', $said);
    }

    /** With the tick for costs and without the right to know what people earn: the pay is one sum, and no way leads to its parts. */
    public function test_pay_is_one_sum_without_names(): void
    {
        $id = $this->project->id;
        $performer = \App\Models\Performer::where('name', 'Elşən')->value('id');
        $line = $this->project->estimates()->first()->lines()->sole();
        $all = $this->all('pricer', 'xercler', 'costs', ['layihe' => $id, 'dovr' => 'butun']);
        $this->assertMatchesRegularExpression('/İş haqqı/u', $all['page']);
        $this->assertStringContainsString('400,00', $all['page']);
        foreach ([[], ['nov' => 'is'], ['usta' => $performer], ['q' => 'Elşən'], ['movqe' => $line->code()], ['movqesiz' => '1'], ['yazan' => $this->people['director']->id]] as $more) {
            foreach ($this->all('pricer', 'xercler', 'costs', ['layihe' => $id, 'dovr' => 'butun', ...$more]) as $where => $text) {
                foreach (['Rauf', 'Qarovul', ...isset($more['q']) ? [] : ['Elşən']] as $secret) {
                    $this->assertStringNotContainsString($secret, $text, json_encode($more).", {$where}: {$secret}");
                }
                // Whose pay it is cannot be chosen: the address of one master shows what stands there without it.
                if (isset($more['usta'])) {
                    // With the kopecks: 311 alone is also a part of somebody's id.
                    $this->assertDoesNotMatchRegularExpression('/311[.,]77/', $text, $where);
                    $this->assertMatchesRegularExpression('/400,00|\b400\b/', $text, $where);
                }
            }
        }
        foreach ($this->all('pricer', 'plan-fakt', 'plan', ['layihe' => $id]) as $where => $text) {
            foreach (['Elşən', 'Rauf', 'Qarovul'] as $secret) {
                $this->assertStringNotContainsString($secret, $text, "{$where}: {$secret}");
            }
        }
    }
}
