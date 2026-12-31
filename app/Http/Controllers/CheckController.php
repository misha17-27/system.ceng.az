<?php

namespace App\Http\Controllers;

use App\Models\EstimateLine;
use App\Support\Drawing\DrawingCheck;
use App\Support\Drawing\Gap;
use App\Support\Summary\Outside;
use App\Support\Supply\Supply;
use Illuminate\Http\Request;

/** What the drawings say against what the estimate says. */
class CheckController extends Controller
{
    public function index(Request $request, int $id)
    {
        $project = $this->project($request, $id, tenders: true);
        $state = $this->word($request, 'hal');
        $check = $state === 'uygun' ? new DrawingCheck($project) : DrawingCheck::questions($project);
        [$sum, $unknown] = $check->risk();
        $silent = $check->silent();
        // Without a drawing nobody expects its quantities.
        $drawn = $check->drawings->isNotEmpty();
        $page = [
            'project' => $project, 'check' => $check, 'edits' => $project->isInWork(), 'planned' => EstimateLine::whereNull('removed_in')->whereIn('estimate_id', $project->estimates()->reorder()->select('id'))->exists(),
            'counts' => ['open' => $check->open()->count(), 'decided' => $check->decided()->count(), 'equal' => $check->settled(), 'silent' => $drawn ? $silent->count() : 0],
            'risk' => $sum, 'unknown' => $unknown, 'unread' => $check->unread(),
            'unasked' => $state === '' ? Supply::unasked($check, $request->user()) : collect(),
        ];

        return match ($state) {
            'uygun' => view('check.equal', [...$page, 'gaps' => $this->paged($check->equal->values())]),
            'qalan' => view('check.silent', [...$page, 'lines' => $silent->simplePaginate(self::PAGE, pageName: 'sehife')->withQueryString()]),
            default => view('check.index', [...$page, 'hasExtras' => $request->user()->seesStock() && Outside::count($project, $request->user()) !== null, 'lists' => [
                'aciq' => $this->paged($check->open(), 'aciq')->fragment('aciq'),
                'qerar' => $this->paged($check->decided()->sortByDesc(fn (Gap $gap) => $gap->last()?->id)->values(), 'qerar')->fragment('qerar'),
            ]]),
        };
    }
}
