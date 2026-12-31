<?php

namespace Tests\Feature;

use App\Models\EstimateLine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\BuildsProject;
use Tests\TestCase;

/** A sum that is not all of it says why wherever it stands: on the page with a way to put it right, in Excel and on paper in words. */
class ReasonsTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

    private const MATERIAL = 'Alış qiyməti məlum deyil: Dam örtüyü (B01-001); Divar daşı (B01-002)';

    private EstimateLine $roof;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:00');
        $this->buildProject();
        $this->roof = $this->used('1', 'Dam örtüyü');
        $this->used('2', 'Divar daşı');
        $this->spend('100');
    }

    /** Material that has come without a price and is used up. */
    private function used(string $seq, string $name): EstimateLine
    {
        $line = $this->line($seq, '100', more: ['name' => $name]);
        $this->bring($line, '10');
        $this->useOnSite($line, '10');

        return $line;
    }

    /** As a person reads it: a name is a link, and nothing stands between it and the sign behind it. */
    private function read(TestResponse $page): string
    {
        return str_replace([' ;', ' .'], [';', '.'], $this->said($page));
    }

    /** @return array<string, array> every page with the cost of the project */
    private function pages(): array
    {
        $id = $this->project->id;

        return ['projects.show' => [$id], 'projects.result' => [$id], 'summary.plan' => ['layihe' => $id], 'summary.costs' => ['layihe' => $id, 'dovr' => 'butun']];
    }

    /** @return array<string, string> the texts of both reports on paper and in Excel */
    private function papers(): array
    {
        $said = [];
        foreach (['plan-fakt' => 'summary.plan', 'xercler' => 'summary.costs'] as $report => $page) {
            $chosen = [$report, ...$this->pages()[$page]];
            $said["{$report} on paper"] = $this->read($this->get(route('summary.print', $chosen))->assertOk());
            file_put_contents($path = $this->tempFile(), $this->get(route('summary.excel', $chosen))->assertOk()->streamedContent());
            $said["{$report} in Excel"] = implode("\n", array_map(fn (array $row) => implode(' ', array_filter($row, filled(...))), IOFactory::load($path)->getActiveSheet()->toArray(null, false, false)));
        }

        return $said;
    }

    public function test_every_page_says_why_and_leads_there(): void
    {
        $work = $this->line('3', '500', more: ['name' => 'Suvaq', 'kind' => 'work', 'purchase_price' => null, 'labor_price' => '8', 'sale_price' => '10']);
        $first = $this->deal('Elşən', 'volume', null, $work);
        $second = $this->deal('Rauf', 'volume', null, $work, ['job' => (string) $first->id]);
        $this->accepted($work, '100', [$first->id => '40', $second->id => '60']);
        foreach ($this->pages() as $route => $of) {
            $page = $this->switchTo('director')->get(route($route, $of))->assertOk()->assertSee(route('stock.item', [$this->project->id, $this->roof->ref()]));
            $said = $this->read($page);
            $this->assertStringContainsString('Natamam hesab, çünki: '.self::MATERIAL, $said, $route);
            $this->assertMatchesRegularExpression('/Qiymət yazılmayıb: Elşən[^;]*; Rauf/u', $said, $route);
            $this->assertDoesNotMatchRegularExpression('~</a>\s+[.;]~', $page->getContent(), $route);
            // Whoever sees what things cost and not what people earn hears that something of it is missing, and no name.
            $said = $this->read($this->switchTo('pricer')->get(route($route, $of))->assertOk());
            $this->assertStringContainsString(self::MATERIAL, $said, $route);
            $this->assertStringContainsString('Bəzi iş haqları hələ məlum deyil', $said, $route);
            $this->assertStringNotContainsString('Elşən', $said, $route);
        }
        $this->switchTo('director');
        foreach ($this->papers() as $where => $said) {
            $this->assertStringContainsString('Natamam hesab, çünki: '.self::MATERIAL.'.', $said, $where);
            $this->assertMatchesRegularExpression('/Qiymət yazılmayıb: Elşən[^;]*; Rauf/u', $said, $where);
        }
        $this->switchTo('pricer');
        foreach ($this->papers() as $where => $said) {
            $this->assertStringContainsString('Bəzi iş haqları hələ məlum deyil.', $said, $where);
            $this->assertStringNotContainsString('Elşən', $said, $where);
        }
    }

    public function test_when_the_price_is_known_nothing_is_missing_any_more(): void
    {
        $this->invoice([[$this->roof, '10', '12'], [EstimateLine::where('seq', '2')->sole(), '10', '3']]);
        $this->switchTo('director');
        foreach ($this->pages() as $route => $of) {
            $this->assertStringNotContainsString('Natamam hesab', $this->read($this->get(route($route, $of))->assertOk()), $route);
        }
        foreach ($this->papers() as $where => $said) {
            $this->assertStringNotContainsStringIgnoringCase('natamam', $said, $where);
        }
    }

    /** Of several projects the report names those where something is missing, and of a month or of one kind the materials themselves. */
    public function test_several_projects_a_month_and_one_kind(): void
    {
        foreach (range(3, 7) as $number) {
            $this->used((string) $number, "Boru {$number}");
        }
        $this->makeProject('Tam hesab');
        $costs = fn (array $of) => $this->switchTo('director')->get(route('summary.costs', $of))->assertOk();
        $page = $costs(['dovr' => 'butun']);
        $this->assertMatchesRegularExpression("/Bu layihələrdə hər şey məlum deyil: {$this->project->code}(?! *;)/u", $this->read($page));
        $page->assertSee(route('summary.costs', ['dovr' => 'butun', 'layihe' => $this->project->id]));
        $id = $this->project->id;
        foreach ([['layihe' => $id, 'bas' => '2026-12-01'], ['layihe' => $id, 'dovr' => 'butun', 'nov' => 'material']] as $of) {
            $this->assertStringContainsString(self::MATERIAL.'; Boru 3 (B01-003); Boru 4 (B01-004); Boru 5 (B01-005) və daha 2', $this->read($page = $costs($of)), json_encode($of));
            $this->assertDoesNotMatchRegularExpression('~</a>\s+[.;]~', $page->getContent());
        }
        // Nothing of the expenses is missing.
        $this->assertStringNotContainsString('Natamam', $this->read($costs(['layihe' => $id, 'dovr' => 'butun', 'nov' => 'itki'])));
    }
}
