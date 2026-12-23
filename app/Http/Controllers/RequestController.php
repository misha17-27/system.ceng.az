<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\PicksItems;
use App\Models\MaterialRequest;
use App\Models\MaterialRequestLine;
use App\Models\Project;
use App\Rules\Amount;
use App\Support\Items;
use App\Support\Notices;
use App\Support\Purchasing;
use App\Support\Supply;
use Illuminate\Http\Request;

class RequestController extends Controller
{
    use PicksItems;

    public function __construct(private Purchasing $purchasing) {}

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
        $found = $this->find($request, $id)->load(['user', 'lines.attachments', ...array_map(fn ($name) => "lines.{$name}", MaterialRequestLine::ITEM)]);
        $ids = $found->lines->pluck('id')->all();
        Notices::seen($request->user(), "request:{$id}");

        return view('requests.show', [
            'found' => $found, 'project' => $found->project,
            'ordered' => Supply::ordered($ids, withDrafts: false, withSurplus: false), 'reserved' => Supply::ordered($ids, withDrafts: true),
            'arrived' => $this->purchasing->provided($ids),
        ]);
    }

    public function create(Request $request, int $id)
    {
        $project = $this->openProject($request, $id);

        return $this->pickFor($request, $project, 'Yeni material sifarişi', route('requests', $project->id), 'Material sifarişləri');
    }

    public function store(Request $request, int $id)
    {
        return $this->saveLine($request, $this->openProject($request, $id), null);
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

    private function pickFor(Request $request, Project $project, string $title, string $back, string $backText)
    {
        $ref = $this->word($request, 'movqe');
        $need = $ref === '' ? null : collect(Supply::needs($project, [Items::find($project, $ref, $request->user())]))->first();

        return $this->pick($request, $project, ['title' => $title, 'back' => $back, 'backText' => $backText, 'fields' => 'requests.fields', 'need' => $need]);
    }

    private function saveLine(Request $request, Project $project, ?MaterialRequest $found)
    {
        [$item, $data] = $this->chosen($request, $project, [
            'quantity' => ['required', new Amount],
            'needed_on' => 'required|date_format:Y-m-d|after_or_equal:today',
            'note' => 'nullable|string|max:300',
            'excess_reason' => 'nullable|string|max:300',
            'photo' => 'nullable|file|mimes:jpg,png|max:10240',
            'form_key' => 'required|uuid',
        ], ['needed_on.after_or_equal' => 'Bu tarix keçib. Bugünkü və ya sonrakı tarixi seçin.', 'photo.mimes' => 'Yalnız JPG və ya PNG fotosu qəbul edilir.', 'photo.max' => 'Foto 10 MB-dan böyükdür.', 'photo.uploaded' => 'Foto yüklənmədi. Ölçüsü 10 MB-dan çox olmamalıdır.']);
        $data['quantity'] = (string) Amount::parse($data['quantity']);
        unset($data['photo']);
        $line = $this->purchasing->addLine($project, $found, $request->user(), $item, $data, $request->file('photo'));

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
        $this->inBag($bag, fn () => $this->purchasing->cancel($found, $only, $reason));

        return redirect()->route('requests.show', $id)->with('success', $only ? 'Sətir ləğv edildi.' : 'Sifariş ləğv edildi.');
    }
}
