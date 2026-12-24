<?php

namespace Tests;

use App\Models\Drawing;
use App\Models\DrawingLine;
use App\Models\Estimate;
use App\Models\EstimateLine;
use App\Models\ImportDraft;
use App\Models\Project;
use App\Support\DrawingCheck;
use App\Support\Gap;
use Illuminate\Testing\TestResponse;

/** A project with 480 m² of plaster in the estimate, and what is done with its drawings. */
trait ChecksDrawings
{
    use BuildsProject, MakesWorkbook;

    protected EstimateLine $plaster;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:00');
        $this->buildProject();
        // The estimator sees purchase prices here, the manager does not.
        $this->people['estimator']->forceFill(['can_view_costs' => true])->save();
        $this->plaster = $this->line('1', '480', more: ['name' => 'Fasad suvağı']);
    }

    protected function check(?Project $project = null): DrawingCheck
    {
        return new DrawingCheck($project ?? $this->project);
    }

    protected function page(string $route, mixed $parameters, string $who = 'estimator'): string
    {
        return $this->said($this->switchTo($who)->get(route($route, $parameters))->assertOk());
    }

    protected function gapPage(EstimateLine|DrawingLine $line, string $who = 'estimator', ?Project $project = null): string
    {
        return $this->page('gaps.show', [($project ?? $this->project)->id, $this->gap($line, $project)->ref], $who);
    }

    /** @return list<string> what stands between the drawings and the estimate, as "kind state" by name */
    protected function questions(?Project $project = null): array
    {
        $check = $this->check($project);

        return $check->gaps->concat($check->equal)->map(fn (Gap $gap) => "{$gap->name()}: {$gap->kind} {$gap->state()}")->values()->all();
    }

    /**
     * @param  string  $way  "same", or "part" if it belongs to that work
     * @param  array<string, mixed>  $more
     */
    protected function linkGap(Gap $gap, EstimateLine $to, string $way = 'same', array $more = []): TestResponse
    {
        return $this->switchTo('manager')->post(route('gaps.link', [$this->project->id, $gap->ref]), ['movqe' => $to->ref(), 'way' => $way, 'ticked' => $gap->sources->pluck('id')->all(), 'version' => $gap->mark(), ...$more]);
    }

    /** So many units of the drawing make so many units of the estimate. */
    protected function convertGap(Gap $gap, string $per, string $factor, array $more = []): TestResponse
    {
        return $this->switchTo('manager')->post(route('gaps.convert', [$this->project->id, $gap->ref]), ['lines' => [['per' => $per, 'factor' => $factor]], 'version' => $gap->mark(), ...$more]);
    }

    /** @param array<string, mixed> $data what is corrected; the rest stays as it is */
    protected function correctVolume(DrawingLine $line, array $data, string $who = 'manager'): TestResponse
    {
        $url = route('drawings.line.edit', [$line->drawing_id, $line->id]);
        $line = $line->fresh();

        return $this->switchTo($who)->put($url, [...$line->only(['name', 'site_id', 'unit', 'place']), 'quantity' => $line->quantity === null ? null : box($line->quantity), 'version' => $this->versionOf($url), ...$data]);
    }

    protected function eraseVolume(DrawingLine $line): void
    {
        $url = route('drawings.line.edit', [$line->drawing_id, $line->id]);
        $this->switchTo('manager')->delete($url, ['version' => $this->versionOf($url, last: true)])->assertSessionHas('success');
    }

    protected function dropDrawing(Drawing $drawing): TestResponse
    {
        $url = route('drawings.show', $drawing->id);

        return $this->switchTo('manager')->delete(route('drawings.drop', $drawing->id), ['version' => $this->versionOf($url)]);
    }

    protected function newVersion(Drawing $drawing): Drawing
    {
        $this->switchTo('manager')->post(route('drawings.renew', $drawing->id), ['files' => [$this->upload('rev.pdf', self::PDF.$this->key())], 'form_key' => $this->key()])->assertSessionHasNoErrors();

        return Drawing::latest('id')->firstOrFail();
    }

    /** One row of an estimate in Excel, in the order of its template. */
    protected function row(string $seq, string $name, string $quantity, array $more = []): array
    {
        return array_values([
            'seq' => $seq, 'site' => 'B01', 'section' => 'Dam işləri', 'name' => $name, 'spec' => null, 'kind' => 'İş və material', 'unit' => 'm²', 'quantity' => $quantity,
            'sale_price' => '22', 'purchase_price' => '12', 'labor_price' => '5', 'sum' => null, 'note' => null, ...$more,
        ]);
    }

    /** A corrected file for the estimate of the project. @param list<array> $rows */
    protected function renewEstimate(array $rows): void
    {
        $estimate = $this->project->estimates()->first();
        $this->switchTo('estimator')->post(route('estimates.renew', $estimate->id), ['file' => $this->workbook($rows, $estimate->number)])->assertSessionHasNoErrors();
        $url = route('estimates.compare', $estimate->id);
        $this->post($url, ['action' => 'save', 'version' => $this->versionOf($url)])->assertSessionHasNoErrors()->assertRedirect(route('estimates.show', $estimate->id));
    }

    /** Another estimate from a file. @param list<array> $rows */
    protected function loadEstimate(Project $project, array $rows, string $number): Estimate
    {
        $this->switchTo('estimator')->post(route('estimates.upload', $project->id), ['file' => $this->workbook($rows, $number)])->assertSessionHasNoErrors();
        $this->post(route('estimates.store', ImportDraft::latest('id')->first()->id), ['number' => $number, 'vat' => 'ƏDV-siz', 'dated_on' => '2026-12-22', 'form_key' => $this->key()])->assertSessionHasNoErrors();

        return $project->estimates()->where('number', $number)->sole();
    }
}
