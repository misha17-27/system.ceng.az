<?php

namespace Tests;

use App\Models\Drawing;
use App\Models\DrawingLine;
use App\Models\Estimate;
use App\Models\EstimateLine;
use App\Models\ImportDraft;
use App\Models\Project;
use App\Support\Drawing\DrawingCheck;
use App\Support\Drawing\Gap;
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

    protected function assertPostConditions(): void
    {
        parent::assertPostConditions();
        Project::all()->each($this->check(...));
    }

    /** The whole check. Pages leave out what the drawings and the estimate agree about. Whatever has been tried here, they must ask the same. */
    protected function check(?Project $project = null): DrawingCheck
    {
        $tell = fn (DrawingCheck $check) => [
            $check->gaps->map(fn (Gap $gap) => [$gap->mark(), $gap->state(), $gap->history->pluck('id')->all()])->all(), $check->open()->keys()->all(), $check->settled(), $check->silent()->pluck('id')->all(),
        ];
        $whole = new DrawingCheck($project ?? $this->project);
        $this->assertSame($tell($whole), $tell(DrawingCheck::questions($whole->project)));

        return $whole;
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

    /** Another estimate from a file. @param list<array> $rows */
    protected function loadEstimate(Project $project, array $rows, string $number): Estimate
    {
        $this->switchTo('estimator')->post(route('estimates.upload', $project->id), ['file' => $this->workbook($rows, $number)])->assertSessionHasNoErrors();
        $this->post(route('estimates.store', ImportDraft::latest('id')->first()->id), ['number' => $number, 'vat' => 'ƏDV-siz', 'dated_on' => '2026-12-22', 'form_key' => $this->key()])->assertSessionHasNoErrors();

        return $project->estimates()->where('number', $number)->sole();
    }
}
