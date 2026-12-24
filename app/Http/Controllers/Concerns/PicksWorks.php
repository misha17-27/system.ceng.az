<?php

namespace App\Http\Controllers\Concerns;

use App\Models\EstimateLine;
use App\Models\Project;
use App\Support\Items;
use Illuminate\Http\Request;

/** Choosing any line of the estimates, a work or a material. */
trait PicksWorks
{
    private const OFFERED = 50;

    private function workOf(Project $project, mixed $ref): EstimateLine
    {
        abort_unless(is_string($ref) && preg_match('/^[0-9]{1,15}$/', $ref) === 1, 404);

        return Items::works($project, $project->sites->modelKeys())->findOrFail((int) $ref);
    }

    /** @param array{title: string, intro: string, back: string, backText: string, absent?: string} $page */
    private function pickWork(Request $request, Project $project, array $page)
    {
        [$site, $text] = [$this->word($request, 'bina'), $this->word($request, 'q')];
        $sites = $project->sites;
        $chosen = $sites->firstWhere('code', $site);
        $found = Items::matching(Items::works($project, $chosen ? [$chosen->id] : $sites->modelKeys())->get()->toBase(), $text);

        return view('items.lines', [
            ...$page, 'sites' => $sites, 'chosen' => $chosen?->code ?? '', 'query' => $text, 'items' => $found->take(self::OFFERED), 'total' => $found->count(), 'empty' => 'Bu layihənin smetasında hələ mövqe yoxdur.',
            'to' => fn (EstimateLine $line) => "{$request->url()}?movqe={$line->ref()}", 'beside' => $found->take(self::OFFERED)->mapWithKeys(fn (EstimateLine $line) => [$line->ref() => qty($line->plan())." {$line->unit}"]),
        ]);
    }
}
