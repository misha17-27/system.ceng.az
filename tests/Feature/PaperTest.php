<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\BuildsProject;
use Tests\TestCase;

class PaperTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

    /** An offer is printed and signed, a schedule is taken to the site. A page that breaks off after the third column is of no use there. */
    public function test_every_excel_file_fits_on_paper(): void
    {
        $this->buildProject();
        $files = [
            'offers.excel' => $this->offer($this->tender())->id, 'drawings.table.excel' => $this->drawing()->id, 'estimates.excel' => $this->project->estimates()->sole()->id,
            'schedule.excel' => $this->project->id, 'approvals.excel' => $this->project->id, 'cash.excel' => ['bas' => '2026-12-01', 'son' => '2026-12-23'],
            'extras.excel' => $this->project->id, 'summary.excel' => 'plan-fakt',
        ];
        $names = collect(Route::getRoutes()->getRoutesByName())->keys()->filter(fn (string $name) => str_ends_with($name, '.excel'));
        $this->assertEqualsCanonicalizing($names->values()->all(), array_keys($files), 'Every file that can be taken is checked here.');
        $this->switchTo('director');
        foreach ([...collect($files)->map(fn (mixed $what, string $name) => [$name, $what])->values(), ...array_map(fn (string $report) => ['summary.excel', $report], ['xercler', 'hesablasma', 'sifarisciler'])] as [$name, $what]) {
            $path = $this->tempFile();
            file_put_contents($path, $this->get(route($name, $what))->assertOk()->streamedContent());
            $page = IOFactory::load($path)->getActiveSheet()->getPageSetup();
            $this->assertSame(['landscape', true, 1, 0, true], [$page->getOrientation(), $page->getFitToPage(), $page->getFitToWidth(), $page->getFitToHeight(), $page->isRowsToRepeatAtTopSet()], $name);
        }
    }
}
