<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Support\Panel;
use Illuminate\Http\Request;

class PanelController extends Controller
{
    public function index(Request $request)
    {
        $closed = $this->word($request, 'hal') === 'bagli';
        $count = Project::where('status', 'closed')->count();

        return view('panel.index', [
            'closed' => $closed, 'closedCount' => $count,
            'panels' => Project::where('status', $closed ? '=' : '!=', 'closed')->orderByDesc('id')->get()->toBase()->map(fn (Project $project) => new Panel($project)),
        ]);
    }

    public function show(Request $request, int $project, string $figure)
    {
        $panel = new Panel($this->project($request, $project));
        $rows = $panel->behind($figure);
        $unknown = $rows->filter(fn (array $row) => array_key_exists('value', $row) && $row['value'] === null)->count();

        return view('panel.show', [
            'panel' => $panel, 'project' => $panel->project, 'what' => $figure, 'all' => $rows->count(), 'rows' => $this->paged($rows),
            'unknown' => $unknown, 'partly' => $figure === 'maya' ? $panel->money->usedUnknown - $unknown : 0,
        ]);
    }
}
