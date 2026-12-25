<?php

namespace App\Http\Controllers;

use App\Models\Estimate;
use App\Models\ImportDraft;
use App\Support\Drawing\DrawingCheck;
use App\Support\Estimate\EstimateChanges;
use App\Support\Estimate\EstimateImporter;
use App\Support\Estimate\Estimates;
use App\Support\Estimate\EstimateSheet;
use App\Support\ImportProblem;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** A corrected file for an estimate that is here already: first the comparison, then the next version. */
class EstimateUpdateController extends Controller
{
    public function __construct(private EstimateImporter $importer, private Estimates $estimates) {}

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

        return view('estimates.renew', ['estimate' => $estimate, 'project' => $estimate->project, 'draft' => $this->draft($request, $estimate), 'agreed' => $estimate->project->contract()->exists()]);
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
        $lists = [
            'deyisen' => $changes->changed(), 'qiymet' => $changes->refused(), 'nomre' => $changes->renumbered(), 'yeni' => $changes->added(), 'qayidan' => $changes->returned(),
            'cixan' => $changes->removed(),
        ];

        return view('estimates.compare', [...$page,
            'changes' => $changes, 'counts' => array_map(count(...), $lists), 'lists' => collect($lists)->map(fn (iterable $list, string $name) => $this->paged(collect($list)->toBase(), $name)),
            'before' => $changes->before(), 'after' => $changes->total(), 'problems' => $changes->problems(),
        ]);
    }

    /** One form, two buttons: choosing which former lines the unknown rows are, and saving. What has been chosen just now is shown before it is saved. */
    public function store(Request $request, int $id)
    {
        $estimate = $this->find($request, $id);
        if (! $draft = $this->draft($request, $estimate)) {
            return redirect()->route('estimates.show', $id)->with('warning', 'Bu fayl artıq saxlanılıb, təkrar yazılmadı.');
        }
        if ($draft->data['errors']) {
            return redirect()->route('estimates.compare', $id);
        }
        [$known, $typed] = [$draft->data['links'] ?? [], (array) $request->input('links', [])];
        // Where nothing has been chosen there is nothing to find out, and before it is saved the file is compared once more in any case.
        $chosen = $known || $typed ? (new EstimateChanges($estimate, $draft))->choose($typed) : [];
        $again = redirect()->route('estimates.compare', [$id, ...$request->only(['deyisen', 'qiymet', 'nomre', 'yeni', 'qayidan', 'cixan'])])->withInput($request->only(['dated_on', 'note']));
        if ($chosen != $known) {
            $draft->update(['data' => [...$draft->data, 'links' => $chosen]]);

            return $again->with(...$request->input('action') === 'save'
                ? ['warning', 'Yeni versiya hələ saxlanılmayıb: siz mövqe seçdiniz və müqayisə dəyişdi. Yoxlayın və yenidən saxlayın.']
                : ['success', 'Seçimləriniz nəzərə alındı. Müqayisə yenilənib.']);
        }
        if ($request->input('action') !== 'save') {
            return $again;
        }
        $about = $request->validate(['dated_on' => 'nullable|'.self::DAY, 'note' => 'nullable|string|max:300']) + ['dated_on' => null, 'note' => null];
        $saved = $this->estimates->renew($estimate, $draft, $request->user(), $about, function (EstimateChanges $now) use ($request) {
            if ($request->input('version') !== $now->mark()) {
                throw ValidationException::withMessages(['project' => 'Siz baxarkən smeta və ya fayl dəyişib. Müqayisə yenilənib: yoxlayın və yenidən saxlayın.']);
            }
        });

        return redirect()->route('estimates.show', $id)->with(...$saved ? ['success', "Versiya {$estimate->version} saxlanıldı. {$saved->summary()}.".DrawingCheck::again($estimate->project)] : ['warning', 'Bu fayl artıq saxlanılıb, təkrar yazılmadı.']);
    }
}
