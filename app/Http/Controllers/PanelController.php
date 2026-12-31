<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Support\Change\Changes;
use App\Support\Control\Overdue;
use App\Support\Control\Panel;
use App\Support\Money\Sums;
use App\Support\Summary\Expected;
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
        [$overdue, $sums] = [new Overdue($ids = $page->pluck('id')->all()), new Sums($ids)];
        [$expected, $waiting] = [new Expected($ids, $sums), Changes::waiting($ids)];

        return view('panel.index', [
            'closed' => $closed, 'closedCount' => $projects->where('status', 'closed')->count(),
            'panels' => $page->through(fn (Project $project) => new Panel($project, $overdue, $sums, $expected, $waiting)),
        ]);
    }

    public function show(Request $request, int $project, string $figure)
    {
        $panel = new Panel($this->project($request, $project));
        $rows = $panel->behind($figure);
        $page = $this->paged($rows);

        return view('panel.show', ['panel' => $panel, 'project' => $panel->project, 'what' => $figure, 'all' => $rows->count(), 'rows' => $page->setCollection($panel->shown($figure, $page->getCollection()))]);
    }
}
