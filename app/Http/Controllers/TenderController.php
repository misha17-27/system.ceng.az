<?php

namespace App\Http\Controllers;

use App\Models\Attachment;
use App\Models\Customer;
use App\Models\Project;
use App\Models\Tender;
use App\Support\Notices;
use App\Support\Tenders;
use App\Support\Totals;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class TenderController extends Controller
{
    /** Files that can be added at once. */
    private const FILES = 10;

    public function __construct(private Tenders $tenders) {}

    public function index(Request $request)
    {
        $archive = $this->word($request, 'hal') === 'arxiv';
        $found = Tender::whereIn('project_id', $request->user()->visibleProjects(tenders: true)->where('projects.status', $archive ? '!=' : '=', 'tender')->select('projects.id'))
            ->with(['project.customer', 'project.offers', 'project.estimates', 'project.contract', 'responsible'])->orderByDesc('project_id')->get()->toBase();
        if (! $archive) {
            // First what has to be handed in, the nearest day on top. Then what waits for the customer.
            $found = $found->sortBy(fn (Tender $tender) => [$tender->daysLeft() === null, $tender->due_on?->format('Y-m-d') ?? '9999'])->values();
        }

        return view('tenders.index', ['tenders' => $this->paged($found), 'archive' => $archive]);
    }

    private function find(Request $request, int $id): Project
    {
        return $request->user()->visibleProjects(tenders: true)->whereHas('tender')->with(['tender', 'customer'])->findOrFail($id);
    }

    public function show(Request $request, int $id)
    {
        $user = $request->user();
        Notices::seen($user, "tender:{$id}");
        $project = $this->find($request, $id)->load(['tender.responsible', 'tender.offer', 'tender.attachments.user', 'offers.user', 'estimates', 'sites', 'members.roles', 'contract']);
        $parts = Totals::parts([$id]);
        [$tender, $offer] = [$project->tender, $project->offers->first()];
        $open = $tender->outcome === null;

        return view('tenders.show', [
            'project' => $project, 'tender' => $tender, 'open' => $open, 'files' => self::FILES,
            'estimates' => $project->estimates->map(fn ($estimate) => ['estimate' => $estimate, 'total' => Totals::sum($parts->where('estimate_id', $estimate->id))]),
            // One thing to do next, and everybody reads whose turn it is. The button for it is the only orange one on the page.
            'next' => match (true) {
                ! $project->isTender() => 'project',
                $tender->outcome === 'accepted' => 'contract',
                ! $open => null,
                $project->estimates->isEmpty() => 'estimate',
                $offer === null => 'offer',
                $offer->submitted_on === null => 'version',
                default => 'outcome',
            },
        ]);
    }

    public function create()
    {
        if (Customer::doesntExist()) {
            return redirect()->route('customers.create')->with('warning', 'Əvvəlcə sifarişçini əlavə edin.');
        }

        return $this->form(new Project, new Tender);
    }

    public function edit(Request $request, int $id)
    {
        $project = $this->find($request, $id);
        $this->mustBeUndecided($project);

        return $this->form($project, $project->tender);
    }

    private function form(Project $project, Tender $tender)
    {
        return view('tenders.form', ['project' => $project, 'tender' => $tender, 'customers' => Customer::orderBy('name')->pluck('name', 'id'), 'people' => Tenders::people(), 'version' => self::version(self::card($project, $tender))]);
    }

    /** The card is kept in two tables, and the form shows both. */
    private static function card(Project $project, Tender $tender): Project
    {
        return $project->withoutRelations()->setRelation('tender', collect([$tender->withoutRelations()]));
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'name' => 'required|string|max:200',
            'customer_id' => 'required|integer|exists:customers,id',
            'representative' => 'nullable|string|max:200',
            'address' => 'nullable|string|max:250',
            'number' => ['nullable', 'string', 'max:60'],
            'due_on' => 'nullable|'.self::DAY,
            'responsible_id' => ['required', 'integer', Rule::in(Tenders::people()->modelKeys())],
        ]);
        if (blank($data['number'] ?? null) && Customer::whereKey($data['customer_id'])->value('sector') === 'state') {
            throw ValidationException::withMessages(['number' => 'Dövlət sifarişçisi üçün tender nömrəsini yazın.']);
        }

        return $data;
    }

    public function store(Request $request)
    {
        $project = $this->tenders->open($request->user(), [...$this->validated($request), ...$request->validate(['form_key' => 'required|uuid'])]);

        return redirect()->route('tenders.show', $project->id)->with(...$project->wasRecentlyCreated ? ['success', "Tender yaradıldı: {$project->code}."] : ['warning', 'Bu tender artıq yaradılıb, təkrar yazılmadı.']);
    }

    public function update(Request $request, int $id)
    {
        $project = $this->find($request, $id);
        $this->tenders->save($project, $this->validated($request), fn (Tender $tender) => $this->guardVersion($request, self::card($project, $tender)));

        return redirect()->route('tenders.show', $id)->with('success', 'Tender saxlanıldı.');
    }

    public function outcome(Request $request, int $id)
    {
        $project = $this->find($request, $id);
        $this->mustBeUndecided($project);

        return view('tenders.outcome', ['project' => $project, 'offers' => $project->offers->where('status', 'approved')]);
    }

    public function decide(Request $request, int $id)
    {
        $project = $this->find($request, $id);
        $data = $request->validate([
            'outcome' => ['required', Rule::in(array_keys(Tender::OUTCOMES))],
            'offer_id' => 'nullable|integer|required_if:outcome,accepted',
            'decided_on' => 'required|'.self::DAY.'|before_or_equal:today',
            'reason' => 'nullable|string|max:300|required_if:outcome,lost,declined',
        ], ['outcome.required' => 'Nəticəni seçin.', 'offer_id.required_if' => 'Sifarişçinin qəbul etdiyi versiyanı seçin.', 'reason.required_if' => 'Səbəbi yazın.']);
        $this->tenders->decide($project, $data);

        return redirect()->route('tenders.show', $id)->with('success', match ($data['outcome']) {
            'accepted' => 'Təklif qəbul edildi. İndi müqaviləni yazın.',
            default => 'Nəticə yazıldı. Tender arxivdədir.',
        });
    }

    public function reopen(Request $request, int $id)
    {
        $project = $this->find($request, $id);
        $reason = $this->reason($request, 'ac');
        $this->tenders->reopen($project, $reason);

        return redirect()->route('tenders.show', $id)->with('success', 'Tender yenidən açıldı.');
    }

    /** What the customer sends: the papers of the tender, drawings, an estimate of their own. */
    public function attach(Request $request, int $id)
    {
        $project = $this->find($request, $id);
        $known = function (string $field, UploadedFile $file, Closure $fail): void {
            if (Attachment::kind($file->getRealPath()) === null) {
                $fail("{$file->getClientOriginalName()}: yalnız PDF, DOCX, XLSX, DWG, JPG və PNG qəbul edilir. Köhnə .doc və .xls faylını Word və ya Excel-də açıb yeni formatda saxlayın.");
            }
        };
        // Among several files the wrong one is called by its name.
        $named = collect(Arr::wrap($request->file('files')))->whereInstanceOf(UploadedFile::class)->flatMap(fn (UploadedFile $file, int|string $at) => [
            "files.{$at}.max" => "{$file->getClientOriginalName()}: 10 MB-dan böyükdür.", "files.{$at}.uploaded" => "{$file->getClientOriginalName()}: yüklənmədi. Ölçüsü 10 MB-dan çox olmamalıdır.",
        ]);
        $files = $this->inBag('fayllar', fn () => $request->validate(['files' => 'required|array|max:'.self::FILES, 'files.*' => ['bail', 'required', 'file', 'max:10240', $known]], [
            'files.required' => 'Fayl seçin.', 'files.array' => 'Fayl seçin.', 'files.max' => 'Bir dəfəyə ən çox '.self::FILES.' fayl əlavə etmək olar.', ...$named,
        ]))['files'];
        $added = $this->tenders->attach($project, $files, $request->user());

        return $this->toPart(route('tenders.show', $id), 'fayllar')->with(...$added ? ['success', $added === 1 ? 'Fayl əlavə edildi.' : "{$added} fayl əlavə edildi."] : ['warning', 'Bu fayl artıq əlavə edilib.']);
    }

    public function detach(Request $request, int $id, int $line)
    {
        $project = $this->find($request, $id);
        // Pressing the button twice is no mistake.
        if ($file = $project->tender->attachments()->find($line)) {
            $this->tenders->detach($project, $file);
        }

        return $this->toPart(route('tenders.show', $id), 'fayllar')->with('success', 'Fayl silindi.');
    }
}
