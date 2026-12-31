<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Support\Change\Changes;
use App\Support\Control\Overdue;
use App\Support\Control\Panel;
use App\Support\Money\Sums;
use App\Support\Supply\Supply;
use Illuminate\Http\Request;

class PanelController extends Controller
{
    /** Everything about a project is counted from its operations, and that takes its time. So there are not too many of them on one page. */
    private const PROJECTS = 10;

    public function index(Request $request)
    {
        $closed = $this->word($request, 'hal') === 'bagli';
        $projects = $request->user()->visibleProjects();
        $page = $projects->clone()->with(['contract', 'sites', 'estimates'])->where('status', $closed ? '=' : '!=', 'closed')->orderByDesc('id')->simplePaginate(self::PROJECTS, pageName: 'sehife')->withQueryString();
        [$overdue, $sums, $sources] = [new Overdue($ids = $page->pluck('id')->all()), new Sums($ids), Supply::sourcesOf($ids)];

        return view('panel.index', [
            'closed' => $closed, 'closedCount' => $projects->where('status', 'closed')->count(),
            'panels' => $page->through(fn (Project $project) => new Panel($project, $overdue, $sums, $sources[$project->id])), 'changes' => Changes::waiting($ids),
        ]);
    }

    public function show(Request $request, int $project, string $figure)
    {
        $panel = new Panel($this->project($request, $project));
        $rows = $panel->behind($figure);
        $page = $this->paged($rows);
        $unknown = $rows->filter(fn (array $row) => array_key_exists('value', $row) && $row['value'] === null)->count();

        return view('panel.show', [
            'panel' => $panel, 'project' => $panel->project, 'what' => $figure, 'all' => $rows->count(), 'rows' => $page->setCollection($panel->shown($figure, $page->getCollection())),
            'unknown' => $unknown, 'partly' => $figure === 'maya' ? $panel->money()->usedUnknown() - $unknown : 0,
            // Where there is one building, it would say the same sum once more.
            'buildings' => $figure === 'maya' && $page->onFirstPage() && $panel->project->onlySite() === null ? $panel->buildings() : collect(),
        ]);
    }
}
