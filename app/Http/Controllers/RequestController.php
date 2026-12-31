<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\PicksItems;
use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\MaterialRequest;
use App\Models\MaterialRequestLine;
use App\Models\Project;
use App\Models\ScheduleMaterial;
use App\Rules\Amount;
use App\Support\Approval\Clearance;
use App\Support\Drawing\DrawingCheck;
use App\Support\Drawing\Gap;
use App\Support\Estimate\Estimates;
use App\Support\Notices;
use App\Support\Schedule\Schedule;
use App\Support\Schedule\WorkMaterial;
use App\Support\Supply\DirectUse;
use App\Support\Supply\Items;
use App\Support\Supply\Kept;
use App\Support\Supply\Purchasing;
use App\Support\Supply\Reserves;
use App\Support\Supply\Supply;
use Brick\Math\BigDecimal;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class RequestController extends Controller
{
    use PicksItems;

    public function __construct(private Purchasing $purchasing, private Reserves $reserves) {}

    public function index(Request $request, int $id)
    {
        $project = $this->project($request, $id);

        return view('requests.index', [
            'project' => $project,
            'requests' => MaterialRequest::visibleTo($request->user())->with('user')->withCount('lines')->where('project_id', $project->id)->orderByDesc('id')->simplePaginate(self::PAGE, pageName: 'sehife')->withQueryString(),
        ]);
    }

    private function find(Request $request, int $id, bool $draft = false): MaterialRequest
    {
        $found = MaterialRequest::visibleTo($request->user())->with('project')->findOrFail($id);
        if ($draft) {
            abort_unless($found->user_id === $request->user()->id, 404);
        }

        return $found;
    }

    public function show(Request $request, int $id)
    {
        $found = $this->find($request, $id)->load(['user', 'lines.attachments', 'lines.forSite', ...array_map(fn ($name) => "lines.{$name}", MaterialRequestLine::ITEM)]);
        $ids = $found->lines->pluck('id')->all();
        // Before anybody has decided, nothing is kept for it.
        $decided = $found->lines->filter(fn (MaterialRequestLine $line) => $line->isDecided())->map(fn (MaterialRequestLine $line) => $line->ref())->unique()->all();
        $kept = $decided ? Kept::of($found->project_id, Supply::amounts($found->project_id, $decided)) : [];
        Notices::seen($request->user(), "request:{$id}");

        return view('requests.show', [
            'found' => $found, 'project' => $found->project, 'clearance' => $clearance = Clearance::in($found->project, $found->lines->toBase()->whereNotIn('status', ['cancelled', 'done'])->map(fn (MaterialRequestLine $line) => $line->item())), 'use' => $clearance->left($found->project),
            'ordered' => Supply::ordered($ids, withDrafts: false, withSurplus: false), 'reserved' => Supply::ordered($ids, withDrafts: true),
            'arrived' => $this->purchasing->provided($ids), 'elsewhere' => DirectUse::elsewhere($ids), 'here' => $found->lines->mapWithKeys(fn (MaterialRequestLine $line) => [$line->id => ($kept[$line->ref()] ?? null)?->claims()[$line->id] ?? null])->filter(),
            'freed' => $decided ? Reserves::letGoOf($ids) : [], 'handed' => $decided ? array_filter($this->reserves->handedOutOf($ids), fn (BigDecimal $quantity) => $quantity->isPositive()) : [],
        ]);
    }

    public function create(Request $request, int $id)
    {
        $project = $this->openProject($request, $id);

        return $this->pickFor($request, $project, 'Yeni material sifarişi', route('requests', $project->id), 'Material sifarişləri', $this->planned($request, $project), ...$this->shortage($request, $project));
    }

    /** What stands in the boxes already if somebody comes from the schedule: how much a work still lacks, and until when. By now it may lack nothing. */
    private function planned(Request $request, Project $project): array
    {
        $id = $this->word($request, 'qrafik');
        $row = preg_match('/^[0-9]{1,15}$/', $id) ? ScheduleMaterial::with(ScheduleMaterial::ITEM)->find($id) : null;
        $need = $row?->ref() === $this->word($request, 'movqe') ? Schedule::needsIn($project, collect([$row->item()]))->first(fn (WorkMaterial $need) => $need->row->id === $row->id) : null;
        if (! $need) {
            return [];
        }
        $left = $need->toAsk();

        return [
            'quantity' => $left->isPositive() ? box($left) : '', 'needed_on' => max(today()->format('Y-m-d'), $need->arriveBy()->format('Y-m-d')),
            'note' => mb_substr("İş qrafiki: {$need->work->task->titleBeside($need->item()->site_id)}, {$need->work->task->starts_on->format('d.m.Y')}", 0, 300),
            'for_site_id' => $need->work->task->line->site_id,
        ];
    }

    /**
     * What the drawings need more than the estimate has, see App\Support\Drawing\Gap. By the time it is asked for, the decision may be another one, or the estimate may have the material.
     *
     * @return array{?Gap, ?DrawingCheck}
     */
    private function shortage(Request $request, Project $project): array
    {
        [$ref, $item] = [(string) $request->input('ferq'), (string) $request->input('movqe')];
        if ($ref === '') {
            return [null, null];
        }
        abort_unless($request->user()->checksDrawings() && preg_match('/^'.Gap::REF.'$/', $ref) === 1, 404);
        $check = DrawingCheck::questions($project);
        $gap = $check->find($ref);
        $isIts = fn () => $gap->isOutside() ? $item === '' || $check->materials($gap)->contains(fn (ExtraMaterial $material) => $material->ref() === $item && $gap->isIn($material->unit)) : $item === $gap->line->ref();
        if (! $gap?->isShortage() || ! $isIts()) {
            throw new HttpResponseException(redirect()->route('check', $project->id)->with('warning', Gap::CHANGED));
        }

        return [$gap, $check];
    }

    public function store(Request $request, int $id)
    {
        $project = $this->openProject($request, $id);

        return $this->saveLine($request, $project, null, $this->shortage($request, $project)[0]);
    }

    public function pickLine(Request $request, int $id)
    {
        $found = $this->find($request, $id, draft: true);
        $project = $this->mustBeOpen($found->project);
        if ($found->status !== 'draft') {
            return redirect()->route('requests.show', $id)->with('warning', 'Bu sifariş artıq göndərilib. Yeni sifariş yaradın.');
        }

        return $this->pickFor($request, $project, 'Material əlavə et', route('requests.show', $id), $found->title());
    }

    public function addLine(Request $request, int $id)
    {
        $found = $this->find($request, $id, draft: true);

        return $this->saveLine($request, $this->mustBeOpen($found->project), $found);
    }

    private function pickFor(Request $request, Project $project, string $title, string $back, string $backText, array $planned = [], ?Gap $gap = null, ?DrawingCheck $check = null)
    {
        $ref = $this->word($request, 'movqe');
        // What the estimate does not have may have no code yet.
        $item = $ref === '' ? $gap : Items::find($project, $ref, $request->user());
        $need = $item ? Supply::needs($project, [$item], $check)[$item->ref()] : null;

        $isKnown = $item && ! $item instanceof Gap;

        return $this->pick($request, $project, ['title' => $title, 'back' => $back, 'backText' => $backText, 'fields' => 'requests.fields', 'need' => $need, 'atFirst' => Estimates::atFirst($item),
            // It may lie in the store and be meant for another building or another request.
            'inStore' => $isKnown ? Kept::ofItem($item, $project->id) : null, 'isShared' => $isKnown && $project->shares($item), ...$gap ? [
            'keep' => ['ferq' => $gap->ref], 'preset' => $this->preset($gap, Supply::lacking($gap, $ref === '' ? null : $item, $check)[1], isNew: $ref === ''),
        ] : ['preset' => $planned]]);
    }

    /** What stands in the boxes already. Why more is asked for than is needed, or once more, the person says in their own words: otherwise nobody would notice it. */
    private function preset(Gap $gap, BigDecimal $left, bool $isNew): array
    {
        $why = mb_substr("Cizgi ilə yoxlama: {$gap->summary()} ({$gap->source()})", 0, 300);

        return ['quantity' => $left->isZero() ? '' : box($left), 'name' => $gap->name(), 'unit' => $gap->unit(), 'site_id' => $gap->site()->id, $isNew ? 'extra_reason' : 'note' => $why];
    }

    private function saveLine(Request $request, Project $project, ?MaterialRequest $found, ?Gap $gap = null)
    {
        [$item, $data] = $this->chosen($request, $project, fn (EstimateLine|ExtraMaterial|null $item) => [
            'quantity' => ['required', new Amount],
            // One answer may be that nobody knows yet, but the question has to be answered.
            'for_site_id' => $item && $project->shares($item) ? ['required', Rule::in(['none', ...$project->sites->pluck('id')])] : 'exclude',
            'needed_on' => 'required|date_format:Y-m-d|after_or_equal:today',
            'note' => 'nullable|string|max:300',
            'excess_reason' => 'nullable|string|max:300',
            'photo' => 'nullable|file|mimes:jpg,png|max:10240',
            'form_key' => 'required|uuid',
        ], ['for_site_id.required' => 'Binanı seçin.', 'needed_on.after_or_equal' => 'Bu tarix keçib. Bugünkü və ya sonrakı tarixi seçin.', 'photo.mimes' => 'Yalnız JPG və ya PNG fotosu qəbul edilir.', 'photo.max' => 'Foto 10 MB-dan böyükdür.', 'photo.uploaded' => 'Foto yüklənmədi. Ölçüsü 10 MB-dan çox olmamalıdır.']);
        $data['quantity'] = (string) Amount::parse($data['quantity']);
        unset($data['photo']);
        if (isset($data['for_site_id'])) {
            $data['for_site_id'] = $data['for_site_id'] === 'none' ? null : (int) $data['for_site_id'];
        }
        $line = $this->purchasing->addLine($project, $found, $request->user(), $item, $data, $request->file('photo'), $gap?->isOutside() ? $gap->roots() : []);

        return redirect()->route('requests.show', $line->request_id)->with('success', $line->wasRecentlyCreated ? 'Material əlavə edildi.' : 'Bu material artıq əlavə edilib, təkrar yazılmadı.');
    }

    public function removeLine(Request $request, int $id, int $line)
    {
        $found = $this->find($request, $id, draft: true);
        $this->mustBeOpen($found->project);
        // A second press finds nothing, and that is just what was asked for.
        if ($line = $found->lines()->find($line)) {
            $this->purchasing->removeLine($found, $line);
        }

        return redirect()->route('requests.show', $id)->with('success', 'Sətir silindi.');
    }

    public function destroy(Request $request, int $id, int $draft)
    {
        $this->openProject($request, $id);
        // A second press finds nothing, and that is just what was asked for.
        if (MaterialRequest::where('project_id', $id)->whereKey($draft)->exists()) {
            $this->purchasing->dropDraft($this->find($request, $draft, draft: true));
        }

        return redirect()->route('requests', $id)->with('success', 'Qaralama silindi.');
    }

    public function send(Request $request, int $id)
    {
        $found = $this->find($request, $id, draft: true);
        $this->mustBeOpen($found->project);
        $this->purchasing->send($found, $request->validate(['reasons' => 'array', 'reasons.*' => 'nullable|string|max:300'])['reasons'] ?? []);

        return redirect()->route('requests.show', $id)->with(...$found->status === 'cancelled' ? ['warning', 'Bu sifariş artıq ləğv edilib.'] : ['success', 'Sifariş göndərildi.']);
    }

    public function cancel(Request $request, int $id, ?int $line = null)
    {
        $found = $this->find($request, $id);
        abort_unless($found->canBeCancelledBy($request->user()), 403);
        $this->mustBeOpen($found->project);
        $only = $line ? $found->lines()->findOrFail($line) : null;
        $bag = 'cancel'.$line;
        $reason = $this->reason($request, $bag);
        $this->inBag($bag, fn () => $this->purchasing->cancel($found, $only, $request->user(), $reason));

        return redirect()->route('requests.show', $id)->with('success', $only ? 'Sətir ləğv edildi.' : 'Sifariş ləğv edildi.');
    }
}
