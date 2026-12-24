<?php

namespace App\Http\Controllers;

use App\Models\DailyReport;
use App\Models\ImportDraft;
use App\Support\ImportProblem;
use App\Support\Planning;
use App\Support\Schedule;
use App\Support\ScheduleSheet;
use App\Support\Tasks;
use Illuminate\Http\Request;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/** The schedule in Excel: taken from here with every line of the estimate, filled in with days and people, and loaded back. */
class ScheduleTableController extends Controller
{
    /** How many mistakes are shown at once. */
    private const SHOWN = 200;

    public function create(Request $request, int $id)
    {
        return view('schedule.table', ['project' => $project = $this->openProject($request, $id), 'hasBegun' => DailyReport::where('project_id', $project->id)->where('status', 'approved')->exists(), 'problems' => $request->session()->get('problems', []), 'wrong' => $request->session()->get('wrong', 0)]);
    }

    public function excel(Request $request, int $id)
    {
        $project = $this->openProject($request, $id);
        $sheet = new ScheduleSheet(new Schedule($project), Tasks::people($project, 'seesSchedule'));
        $book = $sheet->book();

        return response()->streamDownload(fn () => (new Xlsx($book))->save('php://output'), $sheet->filename(), ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Cache-Control' => 'private, no-store']);
    }

    public function store(Request $request, int $id, Planning $planning)
    {
        $project = $this->openProject($request, $id);
        $request->validate(ImportDraft::RULES, ImportDraft::TEXTS);
        try {
            $done = $planning->load($project, $request->user(), ScheduleSheet::read($request->file('file')->getRealPath()));
        } catch (ImportProblem $problem) {
            return back()->withErrors(['file' => $problem->getMessage()]);
        }
        if ($done->problems) {
            return redirect()->route('schedule.load', $id)->with(['problems' => array_slice($done->problems, 0, self::SHOWN), 'wrong' => count($done->problems)]);
        }

        // What a person has typed in is never left out without a word.
        $left = "{$done->left} iş qrafikdə cədvəldəkindən fərqlidir: cədvəl götürüləndən sonra dəyişib və olduğu kimi qaldı. Dəyişmək istəyirsinizsə, cədvəli yenidən götürün.";

        return redirect()->route('schedule', $id)->with(array_filter([
            'success' => $done->said === '' ? null : "Cədvəl yükləndi: {$done->said}. Yoxlayın və qrafiki təsdiqləyin.",
            'warning' => match (true) {
                $done->left > 0 => $done->said === '' ? "Cədvəldə yeni heç nə yoxdur. {$left}" : $left,
                $done->said === '' => 'Cədvəldə yeni heç nə yoxdur: bu işlər artıq qrafikdədir.',
                default => null,
            },
        ]));
    }
}
