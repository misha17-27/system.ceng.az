<?php

namespace App\Http\Controllers;

use App\Models\Estimate;
use App\Models\EstimateLine;
use App\Models\ImportDraft;
use App\Models\Project;
use App\Support\EstimateImporter;
use App\Support\Estimates;
use App\Support\ImportProblem;
use App\Support\Text;
use App\Support\Totals;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class EstimateController extends Controller
{
    /** Lines on one page. A phone cannot open thousands of them at once. */
    private const LINES = 200;

    public function __construct(private EstimateImporter $importer, private Estimates $estimates) {}

    public function template()
    {
        return response()->download(resource_path('templates/Smeta_sablonu.xlsx'));
    }

    /** A closed project and a tender that has been decided take no more estimates. */
    private function taking(Request $request, int $id): Project
    {
        $project = $this->mustBeOpen($this->project($request, $id, tenders: true));

        return $project->isTender() ? $this->mustBeUndecided($project) : $project;
    }

    /** Lines are typed in by hand only in a tender. */
    private function tender(Request $request, int $id): Project
    {
        $project = $this->project($request, $id, tenders: true);
        abort_if($project->tender === null, 404);

        return $this->mustBeUndecided($project);
    }

    public function create(Request $request, int $id)
    {
        return view('estimates.upload', ['project' => $this->taking($request, $id)]);
    }

    /** A private customer often has no estimate. Then the work is typed in here, line by line. */
    public function blank(Request $request, int $id)
    {
        $project = $this->tender($request, $id);

        $taken = $project->estimates()->pluck('number');
        for ($number = $taken->count() + 1; $taken->contains((string) $number);) {
            $number++;
        }

        return view('estimates.blank', ['project' => $project, 'estimate' => new Estimate(['number' => (string) $number, 'dated_on' => today()])]);
    }

    public function storeBlank(Request $request, int $id)
    {
        $project = $this->tender($request, $id);
        $key = $request->validate(['form_key' => 'required|uuid'])['form_key'];
        // On a second press the number is taken: by the very estimate that the first one has made.
        $estimate = $project->estimates()->firstWhere('form_key', $key) ?? $this->estimates->blank($project, $request->user(), [...$this->info($request, $project->id), 'form_key' => $key]);

        return redirect()->route('estimates.show', $estimate->id)->with(...$estimate->wasRecentlyCreated ? ['success', 'Smeta yaradıldı. İndi işləri və materialları əlavə edin.'] : ['warning', 'Bu smeta artıq yaradılıb, təkrar yazılmadı.']);
    }

    /** The heading of an estimate that was typed in by hand. */
    public function edit(Request $request, int $id)
    {
        $estimate = $this->handmade($request, $id);

        return view('estimates.blank', ['project' => $estimate->project, 'estimate' => $estimate, 'version' => self::version($estimate->withoutRelations())]);
    }

    public function update(Request $request, int $id)
    {
        $estimate = $this->handmade($request, $id);
        $this->estimates->describe($estimate, ['dated_on' => null, ...$this->info($request, $estimate->project_id, $estimate)], fn () => $this->guardVersion($request, $estimate->withoutRelations()));

        return redirect()->route('estimates.show', $id)->with('success', 'Smeta düzəldildi.');
    }

    private function info(Request $request, int $projectId, ?Estimate $except = null): array
    {
        return $request->validate([
            'number' => ['required', 'string', 'max:60', Rule::unique('estimates')->where('project_id', $projectId)->ignore($except?->id)],
            'dated_on' => 'nullable|'.self::DAY,
            'vat' => ['required', Rule::in(Estimate::VAT)],
        ], ['number.unique' => Estimate::TAKEN]);
    }

    public function upload(Request $request, int $id)
    {
        $project = $this->taking($request, $id);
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
        $draft->setRelation('project', $this->project($request, $draft->project_id, tenders: true));

        return $draft;
    }

    public function preview(Request $request, int $id)
    {
        return view('estimates.preview', ['draft' => $this->draft($request, $id)]);
    }

    public function store(Request $request, int $id)
    {
        $key = $request->validate(['form_key' => 'nullable|uuid'])['form_key'] ?? null;
        // On a second press there is no draft any more, only the estimate that the first one has made of it.
        if (! $estimate = $key ? Estimate::where('user_id', $request->user()->id)->firstWhere('form_key', $key) : null) {
            $draft = $this->draft($request, $id);
            if ($draft->data['errors']) {
                return redirect()->route('estimates.preview', $id);
            }
            $estimate = $this->importer->save($draft, [...$this->info($request, $draft->project_id), 'form_key' => $key], $request->user());
        }

        return redirect()->route('estimates.show', $estimate->id)->with(...$estimate->wasRecentlyCreated ? ['success', 'Smeta saxlanıldı.'] : ['warning', 'Bu smeta artıq saxlanılıb, təkrar yazılmadı.']);
    }

    public function show(Request $request, int $id)
    {
        $estimate = $this->estimate($request, $id)->load(['user', 'lines.site', 'versions']);
        $changes = $request->user()->importsEstimates() && $estimate->project->isUndecided();

        return $this->page($request, $estimate, $estimate->lines, [
            'types' => $changes && $estimate->isHandmade(), 'drops' => $changes, 'offered' => $changes && DB::table('offer_lines')->where('estimate_id', $id)->exists(),
        ]);
    }

    /** As it was before the next version took its place. */
    public function past(Request $request, int $id, int $number)
    {
        $estimate = $this->estimate($request, $id)->load(['user', 'versions']);
        $version = $estimate->versions->firstWhere('version', $number) ?? abort(404);
        $lines = Estimates::linesOf($version);
        $sites = $estimate->project->sites->keyBy('id');
        $lines->each(fn (EstimateLine $line) => $line->setRelation('site', $sites[$line->site_id]));

        return $this->page($request, $estimate, $lines, ['version' => $version]);
    }

    private function page(Request $request, Estimate $estimate, Collection $lines, array $more)
    {
        $sites = $lines->pluck('site')->unique('id')->sortBy('code');
        $chosen = $request->string('site')->toString();
        $query = $request->string('q')->trim()->limit(100, '')->toString();
        if ($chosen !== '') {
            $lines = $lines->filter(fn (EstimateLine $line) => $line->site->code === $chosen);
        }
        foreach (array_filter(explode(' ', Text::fold($query))) as $word) {
            $lines = $lines->filter(fn (EstimateLine $line) => str_contains(Text::fold("{$line->code()} {$line->name} {$line->spec} {$line->section}"), $word));
        }

        return view('estimates.show', ['estimate' => $estimate, 'project' => $estimate->project, 'total' => new Totals($lines), 'lines' => $this->paged($lines, size: self::LINES), ...compact('sites', 'chosen', 'query'), 'version' => null, 'types' => false, 'drops' => false, ...$more]);
    }

    /** Loaded or started by mistake. */
    public function destroy(Request $request, int $id)
    {
        // A second press finds nothing, and that is just what was asked for.
        $estimate = Estimate::whereKey($id)->exists() ? $this->estimate($request, $id) : null;
        if ($estimate) {
            $this->estimates->remove($estimate);
        }

        return redirect()->to($estimate?->project->url() ?? route('tenders'))->with('success', 'Smeta silindi.');
    }

    public function file(Request $request, int $id)
    {
        $estimate = $this->estimate($request, $id);
        abort_if($estimate->isHandmade(), 404);

        return Storage::download($estimate->file, "{$estimate->project->code}_smeta.xlsx");
    }
}
