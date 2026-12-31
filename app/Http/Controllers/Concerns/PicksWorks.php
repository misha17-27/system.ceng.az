<?php

namespace App\Http\Controllers\Concerns;

use App\Models\EstimateLine;
use App\Models\Project;
use App\Support\Supply\Items;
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

    /**
     * @param  array{title: string, intro: string, back: string, backText: string, absent?: string, to?: callable, kept?: array<string, string>}  $page  to: where a line leads, back to this page unless something else is said; kept: what a search must not lose from the address
     * @param  ?callable(EstimateLine): string  $beside  what stands beside a line; how much the estimate has, unless something else is said
     */
    private function pickWork(Request $request, Project $project, array $page, ?callable $beside = null)
    {
        [$site, $text] = [$this->word($request, 'bina'), $this->word($request, 'q')];
        $sites = $project->sites;
        $chosen = $sites->firstWhere('code', '===', $site);
        $found = Items::matching(Items::works($project, $chosen ? [$chosen->id] : $sites->modelKeys())->get()->toBase(), $text);

        return view('items.lines', [
            ...$page, 'sites' => $sites, 'chosen' => $chosen?->code ?? '', 'query' => $text, 'items' => $found->take(self::OFFERED), 'total' => $found->count(), 'empty' => 'Bu layihənin smetasında hələ mövqe yoxdur.',
            'to' => $page['to'] ?? fn (EstimateLine $line) => "{$request->url()}?movqe={$line->ref()}", 'beside' => $found->take(self::OFFERED)->mapWithKeys(fn (EstimateLine $line) => [$line->ref() => $beside ? $beside($line) : qty($line->plan())." {$line->unit}"]),
        ]);
    }
}
