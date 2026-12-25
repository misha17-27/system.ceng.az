<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Support\Control\Panel;
use Illuminate\Http\Request;

class PanelController extends Controller
{
    /** Everything about a project is counted from its operations, and that takes its time. So there are not too many of them on one page. */
    private const PROJECTS = 10;

    public function index(Request $request)
    {
        $closed = $this->word($request, 'hal') === 'bagli';
        $projects = $request->user()->visibleProjects();

        return view('panel.index', [
            'closed' => $closed, 'closedCount' => $projects->clone()->where('status', 'closed')->count(),
            'panels' => $projects->where('status', $closed ? '=' : '!=', 'closed')->orderByDesc('id')->simplePaginate(self::PROJECTS, pageName: 'sehife')->withQueryString()->through(fn (Project $project) => new Panel($project)),
        ]);
    }

    public function show(Request $request, int $project, string $figure)
    {
        $panel = new Panel($this->project($request, $project));
        $rows = $panel->behind($figure);
        $unknown = $rows->filter(fn (array $row) => array_key_exists('value', $row) && $row['value'] === null)->count();

        return view('panel.show', [
            'panel' => $panel, 'project' => $panel->project, 'what' => $figure, 'all' => $rows->count(), 'rows' => $this->paged($rows),
            'unknown' => $unknown, 'partly' => $figure === 'maya' ? $panel->money()->usedUnknown() - $unknown : 0,
        ]);
    }
}
