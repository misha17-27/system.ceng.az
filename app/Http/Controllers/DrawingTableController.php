<?php

namespace App\Http\Controllers;

use App\Models\Drawing;
use App\Models\ImportDraft;
use App\Support\Drawings;
use App\Support\DrawingSheet;
use App\Support\ImportProblem;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/** The quantities of one document in Excel: taken from here with every line of the estimate, filled in and loaded back. */
class DrawingTableController extends Controller
{
    /** How many mistakes are shown at once. */
    private const SHOWN = 200;

    private function find(Request $request, int $id): Drawing
    {
        $drawing = Drawing::with('project')->where('kind', '!=', Drawing::VISIT)->whereIn('project_id', $request->user()->visibleProjects(tenders: true)->select('projects.id'))->findOrFail($id);
        $this->mustBeInWork($drawing->project);

        return $this->mustBeLast($drawing);
    }

    public function create(Request $request, int $id)
    {
        $drawing = $this->find($request, $id);

        return view('drawings.table', ['drawing' => $drawing, 'project' => $drawing->project, 'count' => $drawing->lines()->count(), 'version' => $drawing->mark(), 'problems' => $request->session()->get('problems', []), 'wrong' => $request->session()->get('wrong', 0)]);
    }

    public function excel(Request $request, int $id)
    {
        $sheet = new DrawingSheet($this->find($request, $id));
        $book = $sheet->book();

        return response()->streamDownload(fn () => (new Xlsx($book))->save('php://output'), $sheet->filename(), ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Cache-Control' => 'private, no-store']);
    }

    public function store(Request $request, int $id, Drawings $drawings)
    {
        $drawing = $this->find($request, $id);
        $request->validate([...ImportDraft::RULES, 'only' => 'nullable|in:1'], ImportDraft::TEXTS);
        try {
            $table = (new DrawingSheet($drawing))->read($request->file('file')->getRealPath());
        } catch (ImportProblem $problem) {
            return back()->withErrors(['file' => $problem->getMessage()]);
        }
        $done = $drawings->load($drawing, $table, $request->input('only') === '1', $request->user(), function () use ($request, $drawing) {
            if ($request->input('version') !== $drawing->mark()) {
                throw ValidationException::withMessages(['project' => 'Siz cədvəli yükləyərkən başqa əməkdaş bu sənəddə həcm yazıb. Heç nə silinmədi: sənədə baxın və cədvəli yenidən yükləyin.']);
            }
        });
        if ($done->problems) {
            return redirect()->route('drawings.table', $id)->with(['problems' => array_slice($done->problems, 0, self::SHOWN), 'wrong' => count($done->problems)]);
        }

        return $this->toPart(route('drawings.show', $id), 'hecmler')->with(...$done->isEmpty() ? ['warning', "Cədvəldə yeni heç nə yoxdur: bu həcmlər artıq yazılıb.{$done->kept()}"] : ['success', "Cədvəl yükləndi. {$done->said()}"]);
    }
}
