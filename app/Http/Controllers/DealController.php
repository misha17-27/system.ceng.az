<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\PicksWorks;
use App\Http\Controllers\Concerns\TakesMachines;
use App\Models\Accrual;
use App\Models\Deal;
use App\Models\EstimateLine;
use App\Models\Performer;
use App\Models\Project;
use App\Models\Site;
use App\Rules\Amount;
use App\Support\Control\Tasks;
use App\Support\Labour\Accruing;
use App\Support\Labour\Deals;
use App\Support\Labour\Performers;
use App\Support\Labour\Undone;
use App\Support\Money\Wages;
use App\Support\Notices;
use App\Support\Role;
use App\Support\Supply\Items;
use App\Support\Text;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** The terms of masters, crews, contractors and machines in a project. Who they are and what they do is for everybody who sees the people, what it costs only for seesWages(). */
class DealController extends Controller
{
    use PicksWorks, TakesMachines;

    /** How the pay is counted, as the address says it. */
    public const KINDS = ['ayliq' => 'month', 'gunluk' => 'day', 'hecm' => 'volume', 'goture' => 'fixed'];

    /** So many stages a whole sum has at most. */
    private const STAGES = 20;

    public function __construct(private Deals $deals) {}

    /** @param bool $changes whether the terms are about to change: those of a closed project do not */
    private function find(Request $request, int $id, bool $changes = false): Deal
    {
        $deal = Deal::visibleTo($request->user())->with(['project', ...Deal::NAMED])->findOrFail($id);
        if ($changes) {
            $this->mustBeOpen($deal->project);
        }

        return $deal;
    }

    /** @return callable(): void refuses if somebody has changed the terms since the page was opened */
    private function unchanged(Request $request, Deal $deal): callable
    {
        return function () use ($request, $deal) {
            if ($request->input('version') !== Deals::version($deal)) {
                throw ValidationException::withMessages(['project' => 'Siz yazarkən başqa əməkdaş bu razılaşmanı dəyişib. Aşağıda yoxlayın və yenidən saxlayın.']);
            }
        };
    }

    public function index(Request $request, int $id)
    {
        $project = $this->project($request, $id);
        Notices::seen($request->user(), "workers:{$id}", "workers:{$id}/", "salaries:{$id}");
        $wages = new Wages([$id]);
        // Of an owner who was written at the gate by mistake only old papers are left, unless he has got money.
        $mine = array_column(array_filter($wages->debts, fn (object $his) => $his->paid->isPositive() || array_filter($his->deals, fn (object $deal) => ! $deal->never || $deal->machine_id === null) !== []), null, 'performer');
        $names = Performer::whereIntegerInRaw('id', array_keys($mine))->pluck('name', 'id')->map(Text::fold(...))->sort();
        // Whoever has left stands at the bottom, first those who are still owed something. In a closed project nobody works, not even today.
        [$ended, $present] = $names->keys()->partition(fn (int $who) => $project->isClosed() || array_filter($mine[$who]->deals, fn (object $deal) => ! $deal->never && ($deal->ends_on === null || $deal->ends_on >= today()->format('Y-m-d'))) === []);
        $lists = ['present' => $this->paged($present), 'ended' => $this->paged($ended->sortBy(fn (int $who) => $mine[$who]->debt->isZero())->values(), 'bitib')];
        $shown = [...$lists['present']->items(), ...$lists['ended']->items()];
        $unwritten = Undone::unwritten($id)->get();
        $page = $this->paged($unwritten, 'sertsiz')->fragment('sertsiz');

        return view('deals.index', [
            'project' => $project, 'wages' => $wages, 'undone' => Undone::of($project, $wages), ...$lists, 'performers' => Performer::whereIntegerInRaw('id', $shown)->get()->keyBy('id'),
            'deals' => Deal::with(Deal::NAMED)->where('project_id', $id)->whereIntegerInRaw('performer_id', $shown)->where(fn (Builder $terms) => $terms->whereNull('machine_id')->orWhere(fn (Builder $machines) => $machines->stood()))->orderBy('starts_on')->orderBy('id')->get()->groupBy('performer_id'),
            'unwritten' => $page, 'without' => $unwritten->count(), 'lines' => EstimateLine::with('site')->whereIntegerInRaw('id', $page->pluck('id')->all())->get()->keyBy('id'),
            ...$this->machinesOf($project),
        ]);
    }

    public function show(Request $request, int $id)
    {
        $deal = $this->find($request, $id)->load(['site', 'responsible', 'stages', 'rates']);
        $wages = new Wages([$deal->project_id]);
        // Of a machine that was written by mistake only the old papers are left.
        $edits = $request->user()->editsTerms() && ! $deal->project->isClosed() && ($deal->machine_id === null || ! $deal->isNever());

        return view($deal->machine_id === null ? 'deals.show' : 'machines.stay', [
            'deal' => $deal, 'project' => $deal->project, 'wages' => $wages, 'row' => $wages->deals[$id], 'partners' => $deal->isCompared() ? $deal->partners()->with('performer')->whereKeyNot($id)->get() : collect(),
            'history' => $request->user()->seesWages() ? $deal->history()->with('user')->get() : collect(),
            'accruals' => $deal->accruals()->with(['stage', 'user'])->simplePaginate(self::PAGE, pageName: 'hesablama')->fragment('hesablamalar'), 'done' => Accrual::live()->whereIntegerInRaw('stage_id', $deal->stages->modelKeys())->get()->keyBy('stage_id'),
            'room' => Accruing::room($deal, $wages), 'edits' => $edits, 'canDrop' => $canDrop = $edits && Deals::canGo($deal), 'marked' => $canDrop ? Deals::marked($deal) : null, 'version' => Deals::version($deal), ...$deal->machine_id === null ? [] : $this->timeOf($deal),
        ]);
    }

    public function create(Request $request, int $id)
    {
        $project = $this->openProject($request, $id);
        if ($this->word($request, 'kimi') !== '') {
            $deal = $this->like($project, $request->query('kimi'));

            return view('deals.another', ['project' => $project, 'deal' => $deal, 'performers' => self::offered($deal->kind), 'alike' => $this->alike($request), 'day' => max(today(), $deal->starts_on)]);
        }
        $kind = self::KINDS[$this->word($request, 'nov')] ?? null;
        if ($kind === null) {
            return view('deals.kind', ['project' => $project, 'deal' => null, 'ways' => array_keys(self::KINDS), 'unwritten' => Deal::with('performer')->whereNull('kind')->where('project_id', $id)->orderBy('id')->get(), 'to' => fn (string $word) => $this->to($project, $word)]);
        }

        // The list of accepted work without terms knows from which day on they are needed.
        $day = $this->word($request, 'gun');

        return $this->form($request, new Deal(['project_id' => $id, 'starts_on' => validator(['gun' => $day], ['gun' => self::DAY])->passes() && $day !== '' ? $day : null]), $project, $kind);
    }

    /** Where a way of paying leads. Volume belongs to a line of the estimate, so that one is chosen first. */
    private function to(Project $project, string $word, ?Deal $deal = null): string
    {
        return match (true) {
            self::KINDS[$word] === 'volume' && $deal?->line === null => route('deals.line', [$project->id, 'nov' => $word, ...$deal ? ['razilasma' => $deal->id] : []]),
            $deal !== null => route('deals.edit', [$deal->id, 'nov' => $word]),
            default => route('deals.create', [$project->id, 'nov' => $word]),
        };
    }

    /** The terms that somebody wants to write once more for another person. */
    private function like(Project $project, mixed $id): Deal
    {
        abort_unless(is_string($id) && preg_match('/^[0-9]{1,15}$/', $id) === 1, 404);

        return Deal::ofPeople()->with([...Deal::NAMED, 'stages', 'rates'])->where('project_id', $project->id)->whereNotNull('kind')->findOrFail((int) $id);
    }

    public function edit(Request $request, int $id)
    {
        $deal = $this->find($request, $id, changes: true)->load(['stages', 'rates']);
        if ($deal->machine_id !== null) {
            return $this->machineTerms($request, $deal);
        }
        if (! Deals::isFree($deal)) {
            return view('deals.later', ['project' => $deal->project, 'deal' => $deal, 'people' => self::people($deal->project), 'version' => Deals::version($deal)]);
        }
        $word = $this->word($request, 'nov');
        $kind = $word === '' ? $deal->kind : self::KINDS[$word] ?? null;
        if ($kind === null) {
            // Who came through the gate stays who he is, and only a master has a salary.
            $ways = $deal->isUnknown() && ! $deal->performer->isPerson() ? array_diff(self::KINDS, ['month']) : self::KINDS;

            return view('deals.kind', ['project' => $deal->project, 'deal' => $deal, 'ways' => array_keys($ways), 'unwritten' => collect(), 'to' => fn (string $word) => $this->to($deal->project, $word, $deal)]);
        }

        return $this->form($request, $deal, $deal->project, $kind);
    }

    /** Only what this way of paying needs. */
    private function form(Request $request, Deal $deal, Project $project, string $kind)
    {
        $line = $this->lineOf($request, $request->query('movqe'), $deal, $project, $kind);
        $people = self::people($project);

        return view('deals.form', [
            'project' => $project, 'deal' => $deal, 'kind' => $kind, 'word' => array_search($kind, self::KINDS, true), 'line' => $line, 'others' => $kind === 'volume' ? Deals::jobs($project->id, $line->id, $deal->id) : collect(),
            'performers' => self::offered($kind), 'alike' => $this->alike($request), 'sites' => $project->sites->where('code', '!=', Site::GENERAL)->sortBy('code'), 'people' => $people,
            'responsible' => $deal->responsible_id ?? ($people->first(fn ($person) => $person->hasRole(Role::Foreman)) ?? $people->firstWhere('id', $request->user()->id))?->id, 'version' => $deal->exists ? Deals::version($deal) : null,
        ]);
    }

    /** The line that the terms are about. Null if there is none: only a whole sum can do without. */
    private function lineOf(Request $request, mixed $ref, Deal $deal, Project $project, string $kind): ?EstimateLine
    {
        if (! in_array($kind, Deal::WORK, true) || $kind === 'fixed' && $ref === 'yox') {
            return null;
        }
        $line = $ref === null || $deal->line?->ref() === $ref ? $deal->line : (is_string($ref) && preg_match('/^[0-9]{1,15}$/', $ref) ? Items::works($project, $project->sites->modelKeys())->find((int) $ref) : null);
        if ($line === null && ($ref !== null || $kind === 'volume')) {
            $choice = redirect()->to(route('deals.line', [$project->id, 'nov' => array_search($kind, self::KINDS, true), ...$deal->exists ? ['razilasma' => $deal->id] : []]));

            // A new version of the estimate may have left it out in the meantime. Whoever has chosen none yet is only asked for it.
            throw new HttpResponseException($ref === null || $ref === 'yox' ? $choice : $choice->with('warning', 'Bu mövqe smetada yoxdur və ya çıxarılıb. Başqa mövqe seçin.'));
        }

        return $line;
    }

    /** Which line of the estimate the terms are about. */
    public function line(Request $request, int $id)
    {
        $project = $this->openProject($request, $id);
        $word = isset(self::KINDS[$this->word($request, 'nov')]) ? $this->word($request, 'nov') : 'hecm';
        $deal = $this->word($request, 'razilasma') === '' ? null : Deal::ofPeople()->where('project_id', $id)->findOrFail((int) $this->word($request, 'razilasma'));

        return $this->pickWork($request, $project, [
            'title' => 'Hansı iş üçün?', 'intro' => 'İş smetanın hansı mövqeyidir? Üzərinə basın.', 'back' => $deal ? route('deals.edit', $deal->id) : route('deals.create', $id), 'backText' => 'Geri', 'kept' => ['nov' => $word, ...$deal ? ['razilasma' => $deal->id] : []],
            'to' => fn (EstimateLine $line) => $deal ? route('deals.edit', [$deal->id, 'nov' => $word, 'movqe' => $line->ref()]) : route('deals.create', [$id, 'nov' => $word, 'movqe' => $line->ref()]),
        ]);
    }

    /** Whoever may answer for a master: the foremen and those who lead the project. */
    private static function people(Project $project): Collection
    {
        return Tasks::people($project, 'marksWorkers');
    }

    /** A crew and a contractor have no salary. */
    private static function offered(string $kind): Collection
    {
        return Performer::when($kind === 'month', fn ($query) => $query->where('kind', 'person'))->orderBy('name')->orderBy('id')->get()->toBase()->mapWithKeys(fn (Performer $performer) => [$performer->id => $performer->said()]);
    }

    /** Those of the same name, when the form has come back to ask whether it is one of them. */
    private function alike(Request $request): Collection
    {
        return $request->session()->get('errors')?->has('same') ? Performers::find((string) $request->old('name'), $request->old('phone'))->alike : collect();
    }

    public function store(Request $request, int $id)
    {
        [$project, $user] = [$this->openProject($request, $id), $request->user()];
        if ($request->filled('kimi')) {
            $deal = $this->like($project, $request->input('kimi'));
            $typed = $this->checked($request, [...self::whom($deal->kind), 'starts_on' => $this->days()]);
            $data = Deals::another($deal, $user, $typed['starts_on']);
        } else {
            $typed = $this->terms($request, new Deal(['project_id' => $id]), $project);
            $data = $typed;
        }
        $deal = $this->deals->create($project, $user, [...$data, 'whom' => self::who($typed), ...$request->validate(['form_key' => 'required|uuid'])]);
        $isWritten = $deal->wasRecentlyCreated || $deal->wasChanged();
        [$performer, $day] = [$deal->performer, $deal->starts_on];

        return redirect()->route('deals.show', $deal->id)->with(...$isWritten ? ['success', implode(' ', array_filter([
            'Razılaşma yazıldı.', isset($typed['performer_id']) || $performer->wasRecentlyCreated ? null : "Siyahıdakı kart götürüldü: {$performer->said()}.",
            $day->format('Y-m-d') < $typed['starts_on'] ? "{$performer->name} {$day->format('d.m.Y')} tarixindən ərazidədir, ona görə razılaşma o gündən başlayır." : null,
        ]))] : ['warning', 'Bu razılaşma artıq yazılıb, təkrar yazılmadı.']);
    }

    public function update(Request $request, int $id)
    {
        $deal = $this->find($request, $id, changes: true);
        if ($deal->machine_id !== null) {
            return $this->saveMachine($request, $deal);
        }
        $isUnknown = $deal->isUnknown();
        if (Deals::isFree($deal)) {
            $data = $this->terms($request, $deal, $deal->project);
            $data = [...$data, ...$isUnknown ? [] : ['whom' => self::who($data)]];
        } else {
            if ($request->has('starts_on')) {
                // The page was opened while everything could still be changed. Nobody is told that it was written if only a part of it can be.
                $this->unchanged($request, $deal)();
            }
            $data = $this->checked($request, ['ends_on' => ['nullable', ...array_slice($this->days(), 1)], 'responsible_id' => $this->responsible($deal->project), ...$deal->kind === 'volume' ? $this->volumes() : []]);
        }
        $this->deals->update($deal, $request->user(), $data, $this->unchanged($request, $deal));

        return redirect()->route('deals.show', $id)->with('success', $isUnknown ? 'Razılaşma yazıldı.' : 'Razılaşma saxlanıldı.');
    }

    /** What was typed about the terms, of a way of paying that was chosen before. */
    private function terms(Request $request, Deal $deal, Project $project): array
    {
        $kind = self::KINDS[(string) $request->string('nov')] ?? abort(404);
        $line = $this->lineOf($request, $request->input('movqe'), $deal, $project, $kind);
        $data = $this->checked($request, [
            ...$deal->exists && $deal->isUnknown() ? [] : self::whom($kind), 'starts_on' => $this->days(), 'ends_on' => ['nullable', ...array_slice($this->days(), 1), 'after_or_equal:starts_on'], 'responsible_id' => $this->responsible($project),
            'site_id' => ['nullable', 'integer', 'digits_between:1,15', Rule::exists('sites', 'id')->where('project_id', $project->id)], 'title' => [$kind === 'fixed' ? 'required' : 'nullable', 'string', 'max:300'],
            'month_rule' => $kind === 'month' ? ['required', Rule::in(array_keys(Deal::MONTH_RULES))] : 'exclude', ...$kind === 'volume' ? ['unit' => 'required|string|max:20', ...$this->volumes(), 'job' => 'nullable|string|max:20'] : [],
            // Somebody who may not write a price has no box for it.
            'price' => $request->user()->editsPrices() ? ['nullable', new Amount(allowZero: true, scale: $kind === 'volume' ? 4 : 2)] : 'exclude',
            'lines' => ['nullable', 'array', 'max:'.self::STAGES], 'lines.*.name' => 'nullable|string|max:200', 'lines.*.amount' => ['nullable', new Amount(allowZero: true, scale: 2)],
        ]);
        $stages = [];
        foreach ($data['lines'] ?? [] as $row => $stage) {
            if (filled($stage['name'] ?? null)) {
                $stages[$row] = ['name' => Text::clean($stage['name']), 'amount' => $this->number($stage['amount'] ?? null)];
            } elseif (filled($stage['amount'] ?? null)) {
                throw ValidationException::withMessages(["lines.{$row}.name" => 'Mərhələnin adını yazın.']);
            }
        }

        return [...$data, 'kind' => $kind, 'estimate_line_id' => $line?->id, 'stages' => $stages, 'title' => isset($data['title']) ? Text::clean($data['title']) : null];
    }

    /** With the numbers as the database wants them. */
    private function checked(Request $request, array $rules): array
    {
        $data = $request->validate($rules, [
            'performer_id.*' => 'Siyahıdan seçin.', 'name.required_without' => 'Siyahıdan seçin və ya adını yazın.', 'performer_kind.*' => 'Siyahıdan seçin.', 'starts_on.required' => 'İlk iş gününü yazın.', '*.before' => 'İli düzgün yazın.', 'ends_on.after_or_equal' => 'Son gün ilk gündən əvvəl ola bilməz.',
            'responsible_id.required' => 'Kim cavab verəcək? Əməkdaşı seçin.', 'responsible_id.*' => 'Bu əməkdaş layihədə deyil. Siyahıdan başqasını seçin.', 'site_id.*' => 'Binanı siyahıdan seçin.', 'title.required' => 'Nə iş görəcək? Yazın.', 'month_rule.*' => 'Necə hesablanacağını seçin.',
            'unit.required' => 'Ölçü vahidini yazın. Məsələn: m²', 'lines.max' => 'Ən çox '.self::STAGES.' mərhələ yazmaq olar.',
        ]);
        if (isset($data['performer_id'], $data['name'])) {
            throw ValidationException::withMessages(['performer_id' => 'Həm siyahıdan seçmisiniz, həm də ad yazmısınız. Birini saxlayın.']);
        }
        foreach (['quantity', 'settled_quantity', 'price'] as $box) {
            if (array_key_exists($box, $data)) {
                $data[$box] = $this->number($data[$box]);
            }
        }

        return $data;
    }

    private function number(mixed $typed): ?string
    {
        return blank($typed) ? null : (string) Amount::parse($typed);
    }

    /** @return list<string> */
    private function days(): array
    {
        return ['required', ...explode('|', self::DAY), 'before:2100-01-01'];
    }

    private function responsible(Project $project): array
    {
        return ['required', 'integer', Rule::in(self::people($project)->pluck('id'))];
    }

    private function volumes(): array
    {
        return ['quantity' => ['nullable', new Amount], 'settled_quantity' => ['nullable', new Amount(allowZero: true)]];
    }

    /** Somebody out of the list, or a new one. Only a master has a salary, so then nobody asks what he is. */
    private static function whom(string $kind): array
    {
        return [
            'performer_id' => ['nullable', 'integer', 'digits_between:1,15', Rule::exists('performers', 'id')], 'name' => 'nullable|required_without:performer_id|string|max:150', 'phone' => 'nullable|string|max:40',
            'performer_kind' => $kind === 'month' ? 'exclude' : ['nullable', Rule::in(array_keys(Performer::KINDS))], 'same' => 'nullable|string|max:20',
        ];
    }

    /** See Performers::take(). */
    private static function who(array $data): array
    {
        return ['performer_id' => isset($data['performer_id']) ? (int) $data['performer_id'] : null, 'name' => $data['name'] ?? null, 'phone' => $data['phone'] ?? null, 'kind' => $data['performer_kind'] ?? null, 'same' => $data['same'] ?? null];
    }

    public function price(Request $request, int $id)
    {
        $deal = $this->find($request, $id, changes: true)->load('rates');
        $isNext = $deal->kind !== 'fixed' && $deal->rates->isNotEmpty();
        $data = $request->validate([
            'price' => ['required', new Amount(allowZero: true, scale: $deal->kind === 'volume' ? 4 : 2)], 'from' => $isNext ? $this->days() : 'exclude', 'reason' => 'nullable|string|max:300',
            'lines' => 'nullable|array|max:'.self::STAGES, 'lines.*.amount' => ['nullable', new Amount(allowZero: true, scale: 2)],
        ], ['price.required' => 'Qiyməti yazın.', 'from.required' => 'Yeni qiymət hansı gündən olacaq? Yazın.', 'from.before' => 'İli düzgün yazın.']);
        $changed = $this->deals->price($deal, $request->user(), $isNext ? Carbon::parse($data['from']) : null, Amount::parse($data['price']),
            array_filter(array_map(fn (array $stage) => $this->number($stage['amount'] ?? null), $data['lines'] ?? []), fn (?string $amount) => $amount !== null), isset($data['reason']) ? Text::clean($data['reason']) : null, $this->unchanged($request, $deal));

        return $this->toPart(route('deals.show', $id), 'qiymet')->with('success', 'Qiymət yazıldı.'.($changed ? " Yeni qiymətlə yenidən yazılan hesablamalar: {$changed}." : ''));
    }

    /** The button stands here and on the page of the day, so whoever presses it stays where he is. */
    public function leave(Request $request, int $id)
    {
        $deal = $this->find($request, $id, changes: true);
        if ($deal->machine_id !== null) {
            return $this->go($request, $deal);
        }
        $isLeaving = $this->inBag('getdi', function () use ($request, $deal) {
            $data = $request->validate(['taken' => 'nullable|string|max:100', 'day' => [...$this->days(), 'before_or_equal:today']], ['day.required' => 'Son iş gününü yazın.', 'day.before_or_equal' => 'Bu gün hələ gəlməyib. Son iş gününü yazın.']);

            return $this->deals->leave($deal->performer, $deal->project, Carbon::parse($data['day']), $data['taken'] ?? null);
        });

        return back(fallback: route('deals.show', $id))->with(...$isLeaving ? ['success', "İşdən çıxıb: {$deal->performer->name}. Qayıtsa, yeni razılaşma yazılır."] : ['warning', "{$deal->performer->name} artıq işdən çıxıb."]);
    }

    public function destroy(Request $request, int $id, int $line)
    {
        $project = $this->openProject($request, $id);
        // A second press finds nothing, and that is just what was asked for.
        if ($deal = Deal::with(['project', ...Deal::NAMED])->where('project_id', $id)->find($line)) {
            $this->deals->drop($deal, $this->unchanged($request, $deal), $request->string('taken')->value());
        }

        return redirect()->route('deals', $project->id)->with('success', $deal?->machine ? "Silindi: {$deal->machine->title()}." : 'Razılaşma silindi.');
    }
}
