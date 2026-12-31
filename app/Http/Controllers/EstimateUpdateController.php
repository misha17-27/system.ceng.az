<?php

namespace App\Http\Controllers;

use App\Models\Change;
use App\Models\Estimate;
use App\Models\ImportDraft;
use App\Support\Change\ChangeFile;
use App\Support\Change\Changes;
use App\Support\Drawing\DrawingCheck;
use App\Support\Estimate\EstimateChanges;
use App\Support\Estimate\EstimateImporter;
use App\Support\Estimate\Estimates;
use App\Support\Estimate\EstimateSheet;
use App\Support\ImportProblem;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** A corrected file for an estimate that is here already: first the comparison, then the next version, or a request where it changes what was signed. */
class EstimateUpdateController extends Controller
{
    /** The lists of the comparison, and by the same names their pages in the address. */
    private const LISTS = ['deyisen', 'qiymet', 'nomre', 'yeni', 'qayidan', 'cixan', 'qalan'];

    public function __construct(private EstimateImporter $importer, private Estimates $estimates, private Changes $changes) {}

    private function find(Request $request, int $id): Estimate
    {
        $estimate = $this->estimate($request, $id);
        $this->mustBeInWork($estimate->project);

        return $estimate;
    }

    private function draft(Request $request, Estimate $estimate): ?ImportDraft
    {
        return ImportDraft::where('estimate_id', $estimate->id)->where('user_id', $request->user()->id)->first();
    }

    public function create(Request $request, int $id)
    {
        $estimate = $this->find($request, $id);

        return view('estimates.renew', ['estimate' => $estimate, 'project' => $estimate->project, 'draft' => $this->draft($request, $estimate), 'agreed' => $estimate->project->contract !== null, 'frozen' => $estimate->project->hasAgreedEstimates()]);
    }

    /** The present version in our template: the file it was loaded from may be older than the contract prices, or there may be none. */
    public function excel(Request $request, int $id)
    {
        $sheet = new EstimateSheet($this->estimate($request, $id));
        $table = $sheet->table();

        return response()->streamDownload(fn () => $table->setPreCalculateFormulas(false)->save('php://output'), $sheet->filename(), ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Cache-Control' => 'private, no-store']);
    }

    public function upload(Request $request, int $id)
    {
        $estimate = $this->find($request, $id);
        $request->validate(ImportDraft::RULES, ImportDraft::TEXTS);
        try {
            $this->importer->receive($request->file('file'), $estimate->project, $request->user(), $estimate);
        } catch (ImportProblem $problem) {
            return back()->withErrors(['file' => $problem->getMessage()]);
        }

        return redirect()->route('estimates.compare', $id);
    }

    public function compare(Request $request, int $id)
    {
        $estimate = $this->find($request, $id);
        if (! $draft = $this->draft($request, $estimate)) {
            return redirect()->route('estimates.renew', $id);
        }
        $page = ['estimate' => $estimate, 'project' => $estimate->project, 'draft' => $draft];
        if ($draft->data['errors']) {
            return view('estimates.compare', [...$page, 'changes' => null]);
        }
        $changes = new EstimateChanges($estimate, $draft);
        $lists = array_combine(self::LISTS, [$changes->changed(), $changes->refused(), $changes->renumbered(), $changes->added(), $changes->returned(), $changes->removed(), $changes->lines->only(array_keys($changes->staying()))]);
        $page += ['changes' => $changes, 'counts' => array_map(count(...), $lists), 'lists' => collect($lists)->map(fn (iterable $list, string $name) => $this->paged(collect($list)->toBase(), $name)), 'problems' => $changes->problems()];
        if (! $changes->needsRequest()) {
            return view('estimates.compare', [...$page, 'file' => null, 'before' => $changes->before(), 'after' => $changes->total()]);
        }
        $file = new ChangeFile($changes);

        return view('estimates.compare', [...$page, 'file' => $file, 'asked' => ChangeFile::known($estimate), 'others' => $file->others()]);
    }

    /** One form, and its buttons: choosing which former lines the unknown rows are, and then saving, or asking for a change of the contract. What has been chosen just now is shown before anything comes of it. */
    public function store(Request $request, int $id)
    {
        $estimate = $this->find($request, $id);
        $action = $request->input('action');
        // On a second press there is no file any more, only the request that the first one has made of it.
        if ($action === 'change' && $change = Change::where(['project_id' => $estimate->project_id, 'form_key' => $request->validate(['form_key' => 'required|uuid'])['form_key']])->first()) {
            return $this->toRequest($change);
        }
        if (! $draft = $this->draft($request, $estimate)) {
            return $this->isGone($id);
        }
        if ($draft->data['errors']) {
            return redirect()->route('estimates.compare', $id);
        }
        [$known, $typed] = [$draft->data['links'] ?? [], (array) $request->input('links', [])];
        // Where nothing has been chosen there is nothing to find out, and before it is saved the file is compared once more in any case.
        $chosen = $known || $typed ? (new EstimateChanges($estimate, $draft))->choose($typed) : [];
        $again = redirect()->route('estimates.compare', [$id, ...$request->only(self::LISTS)])->withInput($request->only(['dated_on', 'note', 'what', 'asked_by']));
        if ($chosen != $known) {
            $draft->update(['data' => [...$draft->data, 'links' => $chosen]]);

            return $again->with(...match ($action) {
                'save' => ['warning', 'Yeni versiya hələ saxlanılmayıb: siz mövqe seçdiniz və müqayisə dəyişdi. Yoxlayın və yenidən saxlayın.'],
                'change' => ['warning', 'Sorğu hələ açılmayıb: siz mövqe seçdiniz və müqayisə dəyişdi. Yoxlayın və yenidən basın.'],
                default => ['success', 'Seçimləriniz nəzərə alındı. Müqayisə yenilənib.'],
            });
        }
        $unchanged = function (EstimateChanges $now) use ($request) {
            if ($request->input('version') !== $now->mark()) {
                throw ValidationException::withMessages(['project' => 'Siz baxarkən smeta və ya fayl dəyişib. Müqayisə yenilənib: yoxlayın və yenidən basın.']);
            }
        };
        if ($action === 'change') {
            $about = $request->validate(Change::rules() + ['form_key' => 'required|uuid'], Change::TEXTS);

            return ($change = $this->changes->fromFile($estimate, $draft, $request->user(), $about, $unchanged)) ? $this->toRequest($change) : $this->isGone($id);
        }
        if ($action !== 'save') {
            return $again;
        }
        $about = $request->validate(['dated_on' => 'nullable|'.self::DAY, 'note' => 'nullable|string|max:300']) + ['dated_on' => null, 'note' => null];
        $saved = $this->estimates->renew($estimate, $draft, $request->user(), $about, $unchanged);

        return $saved ? redirect()->route('estimates.show', $id)->with('success', "Versiya {$estimate->version} saxlanıldı. {$saved->summary()}.".DrawingCheck::again($estimate->project)) : $this->isGone($id);
    }

    private function isGone(int $id): RedirectResponse
    {
        return redirect()->route('estimates.show', $id)->with('warning', 'Bu fayl artıq saxlanılıb, təkrar yazılmadı.');
    }

    private function toRequest(Change $change): RedirectResponse
    {
        return redirect()->route('changes.show', $change->id)->with(...$change->wasRecentlyCreated
            ? ['success', "Dəyişiklik sorğusu açıldı: fayldan {$change->lines()->count()} mövqe götürülüb. İndi onu yoxlayın."]
            : ['warning', 'Bu sorğu artıq açılıb, təkrar yazılmadı.']);
    }
}
