<?php

namespace App\Http\Controllers;

use App\Support\Summary\Outside;
use Illuminate\Http\Request;

/** What was asked for or bought although no estimate has it. */
class OutsideController extends Controller
{
    private const TITLE = 'Smetadan kənar materiallar';

    public function index(Request $request, int $id)
    {
        $project = $this->project($request, $id)->load('sites');
        $table = Outside::table($project, $request->user());

        return view('stock.outside', ['title' => self::TITLE, 'project' => $project, 'table' => $table, 'rows' => $table->page()]);
    }

    public function excel(Request $request, int $id)
    {
        $project = $this->project($request, $id)->load('sites');

        return Outside::table($project, $request->user(), isExcel: true)->download(self::TITLE, [$project->title(), today()->format('d.m.Y').' tarixinə'], 'smetadan_kenar', $project);
    }
}
