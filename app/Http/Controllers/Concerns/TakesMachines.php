<?php

namespace App\Http\Controllers\Concerns;

use App\Models\DailyReport;
use App\Models\Deal;
use App\Models\Machine;
use App\Models\Performer;
use App\Models\Project;
use App\Models\Site;
use App\Support\Labour\Deals;
use App\Support\Labour\Machines;
use App\Support\Report\MachineTime;
use App\Support\Text;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** The terms of a machine: "Texnika gəldi", "Getdi", and what is put right later. They stand at the same addresses as those of a master, but they begin at the gate, before anybody knows the price. */
trait TakesMachines
{
    /** So many machines of the list are offered at a time. */
    private const OFFERED_MACHINES = 10;

    /** On another day nobody remembers the minute any more, and work begins at eight. */
    private const MORNING = '08:00';

    /** "Texnika gəldi": out of the list, where what it is and whose it is stands already, or a new one. */
    public function machine(Request $request, int $id)
    {
        $project = $this->openProject($request, $id);
        [$machine, $report, $query] = [$this->chosenMachine($request), $this->reportOf($request, $id), $this->word($request, 'q')];
        // What stands here now cannot come. Whoever was here before comes again most likely.
        $known = $machine ? null : Machine::matching($query)->whereDoesntHave('deals', fn (Builder $deals) => $deals->where('project_id', $id)->whereNull('ends_on'))->withExists(['deals as was_here' => fn (Builder $deals) => $deals->where('project_id', $id)])
            ->reorder()->orderByDesc('was_here')->orderBy('kind')->orderBy('number')->orderBy('id')->simplePaginate(self::OFFERED_MACHINES, pageName: 'sehife')->withQueryString();
        $day = $report?->work_date ?? $this->dayOf($request);

        return view('machines.arrive', [
            ...$this->choices($request, $project), 'project' => $project, 'machine' => $machine, 'known' => $known, 'whose' => Machines::whose($known ?? []), 'query' => $query, 'deal' => new Deal(['responsible_id' => $request->user()->id, 'site_id' => $report?->site->code === Site::GENERAL ? null : $report?->site_id]),
            'kept' => array_filter(['hesabat' => $report?->id, 'gun' => $report || $day->isToday() ? null : $day->format('Y-m-d')]), 'report' => $report, 'owner' => $machine ? Machine::lastStays([$machine->id])->get($machine->id)?->performer_id : null, 'day' => $day->format('Y-m-d'), 'time' => $day->isToday() ? now()->format('H:i') : self::MORNING,
            'elsewhere' => $this->asked($request, $machine),
        ]);
    }

    /** What the boxes offer, here and where the terms are put right. */
    private function choices(Request $request, Project $project): array
    {
        return ['owners' => self::offered('hour'), 'alike' => $this->alike($request), 'people' => self::people($project), 'sites' => $project->sites->where('code', '!=', Site::GENERAL)->sortBy('code')];
    }

    private function chosenMachine(Request $request): ?Machine
    {
        $id = $this->word($request, 'texnika');
        abort_unless($id === '' || preg_match('/^[0-9]{1,15}$/', $id) === 1, 404);

        return $id === '' ? null : Machine::findOrFail((int) $id);
    }

    /** The report that somebody is writing: its day and its building stand in the form, and he goes back to it afterwards. */
    private function reportOf(Request $request, int $projectId): ?DailyReport
    {
        $id = $this->word($request, 'hesabat');

        return preg_match('/^[0-9]{1,15}$/', $id) === 1 ? DailyReport::with('site')->where('project_id', $projectId)->where('user_id', $request->user()->id)->whereIn('status', DailyReport::OPEN)->find((int) $id) : null;
    }

    /** The day of the page from which somebody has come here. */
    private function dayOf(Request $request): Carbon
    {
        $day = $this->word($request, 'gun');

        return validator(['gun' => $day], ['gun' => 'required|'.self::DAY.'|before_or_equal:today'])->fails() ? today() : Carbon::parse($day);
    }

    /** What the answer "it is here" would say yes to, when the form has come back to ask. */
    private function asked(Request $request, ?Machine $machine, ?Deal $deal = null): ?string
    {
        if (! $request->session()->get('errors')?->has('elsewhere')) {
            return null;
        }
        $machine ??= Machine::numbered($request->old('number'));
        $stay = ($deal ? clone $deal : new Deal)->forceFill(['machine_id' => $machine?->id, 'starts_on' => $request->old('came_on'), 'came_time' => $request->old('came_at'), 'ends_on' => $request->old('gone_on') ?: null, 'gone_time' => $request->old('gone_at') ?: null]);

        return $machine === null ? null : Machines::mark(Machines::others($stay));
    }

    public function arrive(Request $request, int $id)
    {
        [$project, $user, $machine] = [$this->openProject($request, $id), $request->user(), $this->chosenMachine($request)];
        $typed = $request->validate([
            ...$machine ? [] : ['kind' => 'required|string|max:150', 'number' => 'nullable|string|max:60'], ...$machine?->is_own ? [] : self::ownerRules(), ...$this->stayRules($project), 'form_key' => 'required|uuid',
        ], self::stayMessages());
        $deal = app(Machines::class)->arrive($project, $user, [
            ...$machine ? ['machine_id' => $machine->id] : ['kind' => $typed['kind'], 'number' => $typed['number'] ?? null], 'whom' => $machine?->is_own ? null : self::ownerOf($typed), ...self::stayOf($typed), 'form_key' => $typed['form_key'],
        ]);
        $report = $this->reportOf($request, $id);

        return redirect()->to($report && $deal->isInForce($report->work_date) ? route('reports.machines', $report->id) : route('deals.show', $deal->id))->with(...$deal->wasRecentlyCreated ? ['success', implode(' ', array_filter([
            "Yazıldı: {$deal->machine->title()}, {$deal->came()} gəlib.", $machine || $deal->machine->wasRecentlyCreated ? null : 'Bu nömrə siyahıda var idi, ona görə onun kartı götürüldü.',
            $deal->performer === null || isset($typed['name']) === false || $deal->performer->wasRecentlyCreated ? null : "Sahibinin siyahıdakı kartı götürüldü: {$deal->performer->said()}.",
        ]))] : ['warning', 'Bu texnika artıq yazılıb, təkrar yazılmadı.']);
    }

    /** Ours, somebody out of the list, or a new name. */
    private static function ownerRules(): array
    {
        return [
            'whose' => ['nullable', 'required_without:name', function (string $attribute, mixed $value, Closure $fail) {
                if ($value !== 'own' && (preg_match('/^[0-9]{1,15}$/', (string) $value) !== 1 || Performer::whereKey((int) $value)->doesntExist())) {
                    $fail('Siyahıdan seçin.');
                }
            }],
            'name' => 'nullable|required_with:phone|string|max:150', 'phone' => 'nullable|string|max:40', 'same' => 'nullable|string|max:20',
        ];
    }

    /** See Performers::take(). @return ?array null if it is ours */
    private static function ownerOf(array $typed): ?array
    {
        if (isset($typed['whose'], $typed['name'])) {
            throw ValidationException::withMessages(['whose' => 'Həm siyahıdan seçmisiniz, həm də ad yazmısınız. Birini saxlayın.']);
        }

        return ($typed['whose'] ?? null) === 'own' ? null : ['performer_id' => isset($typed['whose']) ? (int) $typed['whose'] : null, 'name' => $typed['name'] ?? null, 'phone' => $typed['phone'] ?? null, 'same' => $typed['same'] ?? null];
    }

    /** What is written about every machine in a project, whether it comes or something is put right. */
    private function stayRules(Project $project): array
    {
        return [
            'site_id' => ['nullable', 'integer', 'digits_between:1,15', Rule::exists('sites', 'id')->where('project_id', $project->id)->whereNot('code', Site::GENERAL)], 'came_on' => [...$this->days(), 'before_or_equal:today'], 'came_at' => 'required|date_format:H:i',
            'operator' => 'nullable|string|max:150', 'responsible_id' => $this->responsible($project), 'ticked' => 'nullable|array', 'ticked.*' => Rule::in(array_keys(Deal::INCLUDED)), 'elsewhere' => 'nullable|string|max:100',
        ];
    }

    /** The same as Machines wants it. */
    private static function stayOf(array $typed): array
    {
        $holds = $typed['ticked'] ?? [];

        return [
            'site_id' => isset($typed['site_id']) ? (int) $typed['site_id'] : null, 'responsible_id' => (int) $typed['responsible_id'], 'starts_on' => $typed['came_on'], 'came_time' => $typed['came_at'], 'operator' => isset($typed['operator']) ? Text::clean($typed['operator']) : null,
            ...array_combine(array_map(fn (string $what) => "with_{$what}", array_keys(Deal::INCLUDED)), array_map(fn (string $what) => in_array($what, $holds, true), array_keys(Deal::INCLUDED))), 'elsewhere' => $typed['elsewhere'] ?? null,
        ];
    }

    private static function stayMessages(): array
    {
        return [
            'kind.required' => 'Nə gəlib? Yazın. Məsələn: Ekskavator', 'whose.required_without' => 'Kimindir? “Bizimdir” və ya sahibini seçin.', 'name.required_with' => 'Sahibinin adını yazın.', 'site_id.*' => 'Binanı siyahıdan seçin.',
            'came_on.required' => 'Hansı gün gəlib? Yazın.', 'came_on.before_or_equal' => 'Bu gün hələ gəlməyib. Texnikanın gəldiyi günü yazın.', '*.before' => 'İli düzgün yazın.', 'came_at.*' => 'Saat neçədə gəlib? Yazın. Məsələn: 08:30',
            'gone_on.required' => 'Hansı gün gedib? Yazın.', 'gone_on.required_with' => 'Hansı gün gedib? Yazın.', 'gone_on.before_or_equal' => 'Bu gün hələ gəlməyib. Texnikanın getdiyi günü yazın.', 'gone_at.*' => 'Saat neçədə gedib? Yazın. Məsələn: 18:00',
            'responsible_id.required' => 'Kim cavab verəcək? Əməkdaşı seçin.', 'responsible_id.*' => 'Bu əməkdaş layihədə deyil. Siyahıdan başqasını seçin.', 'way.*' => 'Siyahıdan seçin.',
        ];
    }

    /** For the page of the masters: what stands in the project now, and what has left it. */
    private function machinesOf(Project $project): array
    {
        $left = Deal::with([...Deal::NAMED, 'site'])->where('project_id', $project->id)->whereNotNull('machine_id')->whereNotNull('ends_on')->stood()->orderByDesc('ends_on')->orderByDesc('id');

        return ['here' => Machines::here($project->id), 'left' => $left->simplePaginate(self::PAGE, pageName: 'geden')->withQueryString()->fragment('texnika')];
    }

    /** How long it has worked here, and on which days. Of whoever is paid by the hour the accruals say it day by day already. */
    private function timeOf(Deal $deal): array
    {
        return ['isTimed' => Machines::isTimed($deal), 'time' => MachineTime::totals([$deal->id])[$deal->id], 'days' => $deal->isOwn() || $deal->kind === 'fixed' ? MachineTime::days($deal)->simplePaginate(self::PAGE, pageName: 'gunler')->withQueryString()->fragment('vaxt') : null];
    }

    /** What stands about a machine in a project. How it is paid changes only until its time is written down, and whose it is only until somebody has been paid for it, too. */
    private function machineTerms(Request $request, Deal $deal)
    {
        if ($deal->isNever()) {
            return redirect()->route('deals.show', $deal->id)->with('warning', Machines::DROPPED);
        }

        return view('machines.terms', [...$this->choices($request, $deal->project), 'deal' => $deal, 'project' => $deal->project, 'isTimed' => Machines::isTimed($deal), 'isUsed' => Deals::isUsed($deal), 'canDrop' => Deals::canGo($deal), 'isPriced' => $deal->rates()->exists(), 'version' => Deals::version($deal), 'elsewhere' => $this->asked($request, $deal->machine, $deal)]);
    }

    private function saveMachine(Request $request, Deal $deal): RedirectResponse
    {
        // What the page has asked for, even if it cannot be changed any more: Machines says so then, instead of leaving it out in silence.
        [$asksWay, $asksOwner] = [$request->has('way') || ! Machines::isTimed($deal), $request->hasAny(['whose', 'name']) || ! Deals::isUsed($deal)];
        $typed = $request->validate([
            ...$asksOwner ? self::ownerRules() : [], ...! $asksWay ? [] : ['way' => ['required', Rule::in(array_keys(Deal::OF_MACHINES))]], ...$this->stayRules($deal->project),
            'gone_on' => ['nullable', 'required_with:gone_at', ...array_slice($this->days(), 1), 'before_or_equal:today'], 'gone_at' => 'nullable|required_with:gone_on|date_format:H:i',
        ], self::stayMessages());
        $whom = $asksOwner ? self::ownerOf($typed) : false;
        if ($whom === null && ($typed['way'] ?? null) === 'fixed') {
            throw ValidationException::withMessages(['way' => 'Öz texnikamıza haqq hesablanmır: “Saat”, “Gün” və ya “Reys” seçin.']);
        }
        app(Machines::class)->update($deal, $request->user(), [...self::stayOf($typed), 'whom' => $whom, 'kind' => $typed['way'] ?? null, 'ends_on' => $typed['gone_on'] ?? null, 'gone_time' => $typed['gone_at'] ?? null], $this->unchanged($request, $deal));

        return redirect()->route('deals.show', $deal->id)->with('success', 'Yadda saxlanıldı.');
    }

    /** "Getdi". The button stands on the page of the machine and in the list of the project, so whoever presses it stays where he is. */
    private function go(Request $request, Deal $deal): RedirectResponse
    {
        $isLeaving = $this->inBag("getdi{$deal->id}", function () use ($request, $deal) {
            $typed = $request->validate(['gone_on' => [...$this->days(), 'before_or_equal:today'], 'gone_at' => 'required|date_format:H:i'], self::stayMessages());

            return app(Machines::class)->go($deal, Carbon::parse($typed['gone_on']), $typed['gone_at']);
        });

        return back(fallback: route('deals.show', $deal->id))->with(...$isLeaving ? ['success', "Getdi: {$deal->machine->title()}, {$deal->gone()}. Qayıtsa, “Texnika gəldi” düyməsini basın."] : ['warning', "{$deal->machine->title()} artıq gedib."]);
    }
}
