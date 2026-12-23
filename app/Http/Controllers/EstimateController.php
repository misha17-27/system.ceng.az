<?php

namespace App\Http\Controllers;

use App\Models\Estimate;
use App\Models\EstimateLine;
use App\Models\ImportDraft;
use App\Support\EstimateImporter;
use App\Support\ImportProblem;
use App\Support\Text;
use App\Support\Totals;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class EstimateController extends Controller
{
    /** Lines on one page. A phone cannot open thousands of them at once. */
    private const LINES = 200;

    public function __construct(private EstimateImporter $importer) {}

    public function template()
    {
        return response()->download(resource_path('templates/Smeta_sablonu.xlsx'));
    }

    public function create(Request $request, int $id)
    {
        return view('estimates.upload', ['project' => $request->user()->visibleProjects()->findOrFail($id)]);
    }

    public function upload(Request $request, int $id)
    {
        $project = $request->user()->visibleProjects()->findOrFail($id);
        $request->validate(['file' => 'required|file|extensions:xlsx|max:5120'], [
            'file.extensions' => 'Yalnız .xlsx faylı qəbul edilir. Foto, skan və PDF yüklənmir.',
            'file.max' => 'Fayl 5 MB-dan böyükdür.',
            'file.uploaded' => 'Fayl yüklənmədi. Ölçüsü 5 MB-dan çox olmamalıdır.',
        ]);
        $file = $request->file('file');
        try {
            $data = $this->importer->parse($file->getRealPath(), $project);
        } catch (ImportProblem $problem) {
            return back()->withErrors(['file' => $problem->getMessage()]);
        }
        ImportDraft::where('project_id', $project->id)->where('user_id', $request->user()->id)->get()->each->delete();
        $draft = ImportDraft::create([
            'project_id' => $project->id, 'user_id' => $request->user()->id, 'data' => $data,
            'filename' => mb_substr($file->getClientOriginalName(), 0, 200), 'file' => $file->storeAs('drafts', Str::random(40).'.xlsx'),
        ]);

        return redirect()->route('estimates.preview', $draft->id);
    }

    private function draft(Request $request, int $id): ImportDraft
    {
        $draft = ImportDraft::where('user_id', $request->user()->id)->findOrFail($id);
        $draft->setRelation('project', $request->user()->visibleProjects()->findOrFail($draft->project_id));

        return $draft;
    }

    public function preview(Request $request, int $id)
    {
        return view('estimates.preview', ['draft' => $this->draft($request, $id)]);
    }

    public function store(Request $request, int $id)
    {
        $draft = $this->draft($request, $id);
        if ($draft->data['errors']) {
            return redirect()->route('estimates.preview', $id);
        }
        $info = $request->validate([
            'number' => ['required', 'string', 'max:60', Rule::unique('estimates')->where('project_id', $draft->project_id)],
            'dated_on' => 'nullable|date_format:Y-m-d',
            'vat' => 'required|in:ƏDV ilə,ƏDV-siz',
        ], ['number.unique' => 'Bu layihədə belə nömrəli smeta artıq var.']);
        $estimate = $this->importer->save($draft, $info, $request->user());

        return redirect()->route('estimates.show', $estimate->id)->with('success', 'Smeta saxlanıldı.');
    }

    private function estimate(Request $request, int $id): Estimate
    {
        return Estimate::with('project')->whereIn('project_id', $request->user()->visibleProjects()->select('projects.id'))->findOrFail($id);
    }

    public function show(Request $request, int $id)
    {
        $estimate = $this->estimate($request, $id)->load(['user', 'lines.site']);
        $lines = $estimate->lines;
        $sites = $lines->pluck('site')->unique('id')->sortBy('code');
        $chosen = $request->string('site')->toString();
        $query = $request->string('q')->trim()->limit(100, '')->toString();
        if ($chosen !== '') {
            $lines = $lines->filter(fn (EstimateLine $line) => $line->site->code === $chosen);
        }
        foreach (array_filter(explode(' ', Text::fold($query))) as $word) {
            $lines = $lines->filter(fn (EstimateLine $line) => str_contains(Text::fold("{$line->code()} {$line->name} {$line->spec} {$line->section}"), $word));
        }

        return view('estimates.show', ['estimate' => $estimate, 'project' => $estimate->project, 'total' => new Totals($lines), 'lines' => $this->paged($lines, size: self::LINES), ...compact('sites', 'chosen', 'query')]);
    }

    public function file(Request $request, int $id)
    {
        $estimate = $this->estimate($request, $id);

        return Storage::download($estimate->file, "{$estimate->project->code}_smeta.xlsx");
    }
}
