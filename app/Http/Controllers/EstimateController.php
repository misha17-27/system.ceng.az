<?php

namespace App\Http\Controllers;

use App\Models\Change;
use App\Models\Drawing;
use App\Models\Estimate;
use App\Models\EstimateLine;
use App\Models\EstimateVersion;
use App\Models\ImportDraft;
use App\Models\Project;
use App\Support\Estimate\EstimateImporter;
use App\Support\Estimate\Estimates;
use App\Support\Estimate\Totals;
use App\Support\Files;
use App\Support\ImportProblem;
use App\Support\Text;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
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

    private function taking(Request $request, int $id): Project
    {
        return $this->mustTakeMore($this->mustBeInWork($this->project($request, $id, tenders: true)));
    }

    /** What was signed was signed about the estimates that are here. More work comes with a change of the contract, and into one of them. */
    private function mustTakeMore(Project $project): Project
    {
        if ($project->hasAgreedEstimates()) {
            throw new HttpResponseException(redirect()->route('projects.show', $project->id)->with('warning', Estimate::NO_MORE));
        }

        return $project;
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
        $project = $this->taking($request, $id);

        // In one that has no lines yet there is nothing to correct.
        return view('estimates.upload', ['project' => $project, 'estimates' => $project->estimates()->has('lines')->get()]);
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
        $info = ['dated_on' => null, ...$this->info($request, $estimate->project_id, $estimate)];
        $this->estimates->describe($estimate, $info, fn () => $this->guardVersion($request, $estimate->withoutRelations(), $info));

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
        $request->validate(ImportDraft::RULES, ImportDraft::TEXTS);
        try {
            $draft = $this->importer->receive($request->file('file'), $project, $request->user());
        } catch (ImportProblem $problem) {
            return back()->withErrors(['file' => $problem->getMessage()]);
        }

        return redirect()->route('estimates.preview', $draft->id);
    }

    private function draft(Request $request, int $id): ImportDraft
    {
        $draft = ImportDraft::where('user_id', $request->user()->id)->whereNull('estimate_id')->findOrFail($id);
        $draft->setRelation('project', $this->project($request, $draft->project_id, tenders: true));

        return $draft;
    }

    public function preview(Request $request, int $id)
    {
        $draft = $this->draft($request, $id);
        $this->mustTakeMore($draft->project);
        // The whole file is unpacked every time that the draft is asked for it.
        $data = $draft->data;

        return view('estimates.preview', ['draft' => $draft, 'data' => $data, ...$data['errors'] ? [] : [
            'total' => Totals::ofRows(array_map(fn (array $row) => (object) $row, $data['rows'])), 'repeated' => $this->importer->repeated($draft->project, $data['rows']),
        ]]);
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
        $estimate = $this->estimate($request, $id)->load(['user', 'lines.site', 'versions.user']);
        [$project, $loads] = [$estimate->project, $request->user()->importsEstimates()];
        $changes = $loads && $project->isUndecided();

        return $this->page($request, $estimate, $estimate->lines, [
            'types' => $changes && $estimate->isHandmade(), 'drops' => $changes, 'offered' => $changes && DB::table('offer_lines')->where('estimate_id', $id)->exists(), 'drawn' => $changes && $project->drawings()->where('kind', '!=', Drawing::VISIT)->exists(),
            'renews' => $loads && $estimate->lines->isNotEmpty() && $project->isInWork(),
            'removed' => $estimate->removedLines()->with('site')->simplePaginate(self::PAGE, pageName: 'cixan')->withQueryString()->fragment('cixan'),
        ]);
    }

    /** As it was before the next version took its place. */
    public function past(Request $request, int $id, int $number)
    {
        $estimate = $this->estimate($request, $id)->load(['user', 'versions.user']);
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

        $page = ['estimate' => $estimate, 'project' => $estimate->project, 'total' => new Totals($lines), 'lines' => $this->paged($lines, size: self::LINES), ...compact('sites', 'chosen', 'query'), 'version' => null, 'types' => false, 'renews' => false, 'drops' => false, 'removed' => collect(), ...$more];

        return view('estimates.show', [...$page, 'frozen' => $estimate->project->hasAgreedEstimates(), 'change' => $request->user()->seesChanges() ? self::changeOf($page['version'] ?? $estimate, $estimate->project) : null]);
    }

    /** The approved change of the contract that has made this version. It has its name from there. */
    private static function changeOf(Estimate|EstimateVersion $version, Project $project): ?Change
    {
        return $version->origin === 'change' ? $project->contract?->approvedChanges->first(fn (Change $change) => $change->title() === $version->note) : null;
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

    /** The file that somebody has sent, byte for byte. */
    public function file(Request $request, int $id, ?int $number = null)
    {
        $estimate = $this->estimate($request, $id);
        $version = $number === null ? $estimate : $estimate->versions()->where('version', $number)->firstOrFail();
        abort_if($version->file === '', 404);

        return Storage::download(Files::found($version->file), "{$estimate->project->code}_smeta".($number === null ? '' : "_v{$number}").'.xlsx');
    }
}
