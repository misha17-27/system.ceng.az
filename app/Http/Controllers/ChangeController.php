<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\FindsChanges;
use App\Http\Controllers\Concerns\TakesFiles;
use App\Models\Attachment;
use App\Models\Change;
use App\Models\Project;
use App\Models\Site;
use App\Rules\Amount;
use App\Support\Change\Aftermath;
use App\Support\Change\ChangeCheck;
use App\Support\Change\ChangeDays;
use App\Support\Change\Changes;
use App\Support\Change\ChangeSums;
use App\Support\Change\ChangeTable;
use App\Support\Change\ChangeTurn;
use App\Support\Change\CustomerView;
use App\Support\Change\Entry;
use App\Support\Change\Source;
use App\Support\Change\Unagreed;
use App\Support\Notices;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/** Requests to change the contract: the list, the form that is filled in on the site, and the page of one of them with whatever this person can do there. */
class ChangeController extends Controller
{
    use FindsChanges, TakesFiles;

    /** So much work without consent stands on one page of it: the list of the requests is below. */
    private const LOOSE = 20;

    /** What the form writes. */
    private const ABOUT = ['what', 'asked_by', 'site_id', 'done_quantity', 'done_unit'];

    public function __construct(private Changes $changes) {}

    public function index(Request $request, int $id)
    {
        $project = $this->project($request, $id)->load('contract');
        // Where a price is still missing, what the other rows add up to is not the difference of the contract.
        $changes = Change::with(['site', 'user'])->withExists(['lines as is_partial' => fn (Builder $rows) => $rows->unpriced()])->where('project_id', $id)->inOrder()->simplePaginate(self::PAGE, pageName: 'sehife')->withQueryString()->fragment('sorgular');

        // Until there is a contract nobody has agreed to anything yet, and the estimate itself is put right.
        $unagreed = $project->contract ? new Unagreed($project) : null;

        return view('changes.index', [
            'project' => $project, 'contract' => $project->contract, 'changes' => $changes, 'waiting' => Changes::waiting([$id])[$id] ?? null,
            'unagreed' => $unagreed, 'loose' => tap($this->paged($unagreed->rows ?? collect(), 'is', self::LOOSE)->fragment('razilasdirilmamis'), fn (Paginator $page) => $unagreed?->explained($page->items())),
            'amounts' => $request->user()->seesSale() ? ChangeSums::amounts($changes->items()) : [],
            'asks' => $project->takesChanges() && $request->user()->asksChanges(),
        ]);
    }

    public function show(Request $request, int $id)
    {
        $change = $this->change($request, $id)->load(['site', 'user', 'decider', 'attachments.user', 'answers.user', 'answers.viewer', 'answers.sender', 'answers.attachments', 'tasks']);
        Notices::seen($request->user(), $change->subject());
        $check = new ChangeCheck($change);
        // The customer has to be asked, or is asked now, and these are the people who can call them or give them the right.
        $isAsked = $change->isOpen() && $change->isCounted() && $check->sums->needsConsent() && ! $check->sums->isAgreed() && $request->user()->editsProjects();

        $rows = $this->paged(ChangeTable::of($check->sums))->fragment('movqeler');

        return view('changes.show', [
            'change' => $change, 'project' => $change->project, 'contract' => $change->project->contract, 'check' => $check, 'sums' => $check->sums, 'turn' => new ChangeTurn($check, $request->user()),
            'left' => $this->paged(collect($change->isOpen() ? $check->surplus() : []), 'artiq')->fragment('artiq'),
            'aftermath' => Aftermath::of($check, $request->user()), 'works' => $this->paged(ChangeDays::table($check), 'isler')->fragment('isler'),
            'rows' => $rows, 'signed' => ChangeTable::signed(array_map(fn (Entry $entry) => $entry->row->estimateLine, $rows->items())),
            'people' => $isAsked ? $change->project->representatives('may_agree') : null,
        ]);
    }

    /** What the customer reads, for paper: what is asked for or agreed to now, or one of the former sheets. */
    public function print(Request $request, int $id)
    {
        $change = $this->change($request, $id)->load(['answers.user', 'project.contract', 'project.customer']);
        [$sums, $one] = [new ChangeSums($change), $this->word($request, 'vereq')];
        if ($one === '' && ($sums->isEmpty() || $sums->isUnknown())) {
            return $this->back($change)->with('warning', $sums->isEmpty() ? 'Hələ heç nə hesablanmayıb: çap etməyə bir şey yoxdur.' : 'Müqavilənin məbləğinin nə qədər dəyişdiyi hələ məlum deyil: bəzi mövqelərin satış qiyməti yazılmayıb.');
        }
        // After a refusal the paper is for another answer, so the former one is not on it.
        $agreed = $sums->needsConsent() && $sums->isAgreed() ? $sums->answer() : null;
        $current = $agreed ?? Changes::current($sums);
        $sheet = $one === '' ? $current : $change->answers->find((int) $one) ?? abort(404);
        // Under what the customer has refused nobody signs that they agree.
        $isCurrent = $sheet->answer !== 'no' && ($change->isOpen() || $change->status === 'approved') && ($sheet->is($current) || $sheet->isLike($current));

        return view('changes.print', [
            'change' => $change, 'project' => $change->project, 'contract' => $change->project->contract, 'sheet' => $sheet, 'isCurrent' => $isCurrent, 'now' => $isCurrent ? CustomerView::contract($sheet) : null,
            'isDraft' => $isCurrent && ! $change->isCounted(), 'signs' => $isCurrent && $sums->needsConsent() && ! $change->project->isClosed(),
        ]);
    }

    /** Without a contract there is nothing to change yet. */
    private function contracted(Request $request, int $id): Project
    {
        $project = $this->openProject($request, $id);
        if ($project->contract()->doesntExist()) {
            throw new HttpResponseException(redirect()->route('changes', $id));
        }

        return $project;
    }

    public function create(Request $request, int $id)
    {
        $project = $this->contracted($request, $id);
        $key = $this->word($request, 'menbe');
        $source = $key === '' ? null : Source::find($project, $request->user(), $key);
        if ($known = $source?->change ?? Changes::known($project, [$key])->first()) {
            return redirect()->route('changes.show', $known->id)->with('warning', 'Bu barədə dəyişiklik sorğusu artıq açılıb.');
        }
        if ($key !== '' && ! $source) {
            return redirect()->route('changes', $id)->with('warning', Source::GONE);
        }

        return $this->form($project, new Change($source ? [...$source->about, 'source' => $source->key] : []), $source);
    }

    public function edit(Request $request, int $id)
    {
        $change = $this->describable($request, $id);

        return $this->form($change->project, $change);
    }

    private function describable(Request $request, int $id): Change
    {
        $change = $this->openChange($request, $id);
        if (! $change->canBeDescribedBy($request->user())) {
            $typed = $request->isMethod('get') ? $request->old('what') : $request->input('what');
            throw new HttpResponseException($this->back($change)->with('warning', ($change->isCounting() ? 'Bu sorğunu onu yazan əməkdaş düzəldir.' : 'Sorğunun vəziyyəti: “'.Change::STATUSES[$change->status].'”. Onu indi dəyişmək olmaz.')
                .(blank($typed) || $typed === $change->what ? '' : " Yazdığınız saxlanılmadı: “{$typed}”.")));
        }

        return $change;
    }

    private function form(Project $project, Change $change, ?Source $source = null)
    {
        return view('changes.form', ['project' => $project, 'change' => $change, 'said' => $source?->said() ?? [], 'buildings' => self::buildings($project), 'version' => self::version(self::about($change)), 'most' => Change::FILES]);
    }

    /** Only what the form shows: while it is open, a colleague may count the rows and the days, and that is no business of this form. */
    private static function about(Change $change): Change
    {
        return $change->withoutRelations()->setRawAttributes(Arr::only($change->getAttributes(), ['id', ...self::ABOUT]));
    }

    /** @return Collection<int, Site> what can be chosen besides the whole project */
    private static function buildings(Project $project): Collection
    {
        return $project->sites()->where('code', '!=', Site::GENERAL)->get()->toBase();
    }

    /** @return array{array<string, mixed>, list<array{name: string, content: string}>, list<\Illuminate\Http\UploadedFile>} what is written, photos, papers */
    private function validated(Request $request, Project $project, ?Change $change = null): array
    {
        [$rules, $texts] = $this->fileRules($request, Change::FILES, 10);
        $buildings = self::buildings($project);
        // What was done without anybody's consent has to be seen by whoever decides on it.
        $isShown = ! $request->filled('done_quantity') || $change?->attachments()->exists();
        $data = $request->validate([
            ...$rules, 'files' => ($isShown ? 'nullable' : 'required').'|array|max:'.Change::FILES,
            ...Change::rules(),
            'site_id' => ['nullable', 'integer', Rule::in($buildings->pluck('id'))],
            'done_quantity' => ['nullable', new Amount], 'done_unit' => 'nullable|required_with:done_quantity|string|max:20',
        ], [
            ...$texts, ...Change::TEXTS, 'files.required' => 'Görülən işin fotosunu və ya ölçü sənədini əlavə edin.',
            'done_unit.required_with' => 'Nə ilə ölçülür? Məsələn: m², m³, ədəd.',
        ]);
        $done = isset($data['done_quantity']) ? (string) Amount::parse($data['done_quantity']) : null;

        return [[
            'what' => $data['what'], 'asked_by' => $data['asked_by'],
            // With one building there was nothing to ask.
            'site_id' => $buildings->count() === 1 ? $buildings->first()->id : $data['site_id'] ?? null,
            'done_quantity' => $done, 'done_unit' => $done === null ? null : $data['done_unit'],
        ], ...$this->photosAndPapers($data['files'] ?? [])];
    }

    public function store(Request $request, int $id)
    {
        $project = $this->contracted($request, $id);
        $key = $request->validate(['form_key' => 'required|uuid', 'source' => 'nullable|string|max:40']);
        [$about, $photos, $papers] = $this->validated($request, $project);
        $change = Source::open($this->changes, $project, $request->user(), [...$key, ...$about], $photos, $papers);

        $isMine = $change->user_id === $request->user()->id;
        // Whoever has opened it cannot change its words either once it was handed on.
        $advice = match (true) {
            $change->canBeDescribedBy($request->user()) => 'Lazımdırsa, onu'.($photos || $papers ? ' və seçdiyiniz faylları' : '').' burada əlavə edin.',
            $change->user->is_active && $change->canBeDescribedBy($change->user) => "Lazımdırsa, bunu {$change->user->full_name} adlı əməkdaşa deyin.",
            $request->user()->editsProjects() => 'Lazımdırsa, “Yenidən hesabla” düyməsini basın və orada əlavə edin.',
            default => 'Lazımdırsa, bunu layihə rəhbərinə deyin.',
        };

        return $this->back($change)->with(...match (true) {
            $change->wasRecentlyCreated => ['success', 'Göndərildi. İndi dəyişiklik hesablanacaq, nəticəsi sizə bildiriləcək.'],
            $change->form_key === $key['form_key'] => ['warning', 'Bu sorğu artıq göndərilib, təkrar yazılmadı.'],
            // What they have written is not lost: it stands in the message.
            default => ['warning', 'Bu barədə sorğunu '.($isMine ? 'siz artıq açmısınız.' : 'başqa əməkdaş artıq açıb.')." Yazdığınız saxlanılmadı: “{$about['what']}”. {$advice}"],
        });
    }

    public function update(Request $request, int $id)
    {
        $change = $this->describable($request, $id);
        [$about, $photos, $papers] = $this->validated($request, $change->project, $change);
        $this->changes->describe($change, $request->user(), $about, $photos, $papers, fn () => $this->guardVersion($request, self::about($change), $about));

        return $this->back($change)->with('success', 'Saxlanıldı.');
    }

    public function attach(Request $request, int $id)
    {
        $change = $this->openChange($request, $id);
        $added = $this->inBag('fayllar', fn () => $this->changes->attach($change, $request->user(), ...$this->photosAndPapers($request->validate(...$this->fileRules($request, Change::FILES, 10))['files'])));

        return $this->toPart(route('changes.show', $id), 'fayllar')->with(...$added ? ['success', $added === 1 ? 'Fayl əlavə edildi.' : "{$added} fayl əlavə edildi."] : ['warning', 'Bu fayl artıq əlavə edilib.']);
    }

    public function detach(Request $request, int $id, int $line)
    {
        $change = $this->openChange($request, $id);
        // A second press finds nothing, and that is just what was asked for.
        if ($file = Attachment::where('attachable_type', $change->getMorphClass())->where('attachable_id', $id)->find($line)) {
            $this->inBag('fayllar', fn () => $this->changes->detach($change, $request->user(), $file));
        }

        return $this->toPart(route('changes.show', $id), 'fayllar')->with('success', 'Fayl silindi.');
    }

    public function withdraw(Request $request, int $id)
    {
        $change = $this->openChange($request, $id);
        $done = $this->sayWhy($request, $change, 'withdraw', 'gerigotur');

        return $this->back($change)->with(...$done ? ['success', 'Sorğu geri götürüldü.'] : ['warning', 'Bu sorğu artıq geri götürülüb.']);
    }
}
