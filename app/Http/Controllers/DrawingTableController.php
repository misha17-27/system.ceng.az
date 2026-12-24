<?php

namespace App\Http\Controllers;

use App\Models\Drawing;
use App\Models\ImportDraft;
use App\Support\Drawings;
use App\Support\DrawingSheet;
use App\Support\ImportProblem;
use App\Support\Text;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/** The quantities of one document in Excel: taken from here with every line of the estimate, filled in and loaded back. */
class DrawingTableController extends Controller
{
    /** How many mistakes are shown at once. */
    private const SHOWN = 200;

    /** How many volumes are named after the table is loaded. The others are in the journal. */
    private const NAMED = 3;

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
        $book = $sheet->book($request->user());

        return response()->streamDownload(fn () => (new Xlsx($book))->save('php://output'), $sheet->filename(), ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Cache-Control' => 'private, no-store']);
    }

    public function store(Request $request, int $id, Drawings $drawings)
    {
        $drawing = $this->find($request, $id);
        $request->validate([...ImportDraft::RULES, 'only' => 'nullable|in:1'], ImportDraft::TEXTS);
        try {
            $table = (new DrawingSheet($drawing))->read($request->file('file')->getRealPath(), $request->user());
        } catch (ImportProblem $problem) {
            return back()->withErrors(['file' => $problem->getMessage()]);
        }
        $done = $drawings->load($drawing, $table, $request->input('only') === '1', $request->user(), function () use ($request, $drawing) {
            if ($request->input('version') !== $drawing->mark()) {
                throw ValidationException::withMessages(['project' => 'Siz cədvəli yükləyərkən bu sənəddə həcm yazılıb və ya düzəldilib. Heç nə silinmədi: sənədə baxın və cədvəli yenidən yükləyin.']);
            }
        });
        if ($done->problems) {
            return redirect()->route('drawings.table', $id)->with(['problems' => array_slice($done->problems, 0, self::SHOWN), 'wrong' => count($done->problems)]);
        }

        $changed = ($texts = $done->corrections()) ? ' Dəyişdi: '.Text::some($texts, self::NAMED).'.' : '';
        $left = ($texts = $done->left()) ? 'Əvvəl bu cədvəldən yüklədiyiniz, indi isə cədvəldə olmayan həcm sənəddə qaldı: '.Text::some($texts, self::NAMED).'. Lazım deyilsə, onu silin.' : '';

        return $this->toPart(route('drawings.show', $id), 'hecmler')->with($done->isEmpty() ? ['warning' => trim("Cədvəldə yeni heç nə yoxdur: bu həcmlər artıq yazılıb.{$done->kept()} {$left}")] : ['success' => "Cədvəl yükləndi. {$done->said()}{$changed}", 'warning' => $left]);
    }
}
