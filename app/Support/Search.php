<?php

namespace App\Support;

use App\Models\Change;
use App\Models\Estimate;
use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\Invoice;
use App\Models\Machine;
use App\Models\MaterialRequest;
use App\Models\Performer;
use App\Models\Project;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\Tender;
use App\Models\User;
use App\Support\Labour\Machines;
use App\Support\Money\InvoiceRows;
use App\Support\Supply\ItemStock;
use App\Support\Supply\Kept;
use App\Support\Supply\Supply;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Database\Eloquent\Collection as Eloquent;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * What was typed or said in the search field. "borc Metal", "borc Rauf", "qalıq sement", "smeta Məktəb", "dəyişiklik Məktəb" and "təchizatçı Metal"
 * name a page; anything else is looked for in all that the person may see. Sums of money never get here:
 * they are on the pages the search leads to, and those check the rights again.
 */
class Search
{
    public const SHOWN = 20;

    /** The words that name a page, the strongest first. */
    private const PAGES = ['borc' => 'debts', 'qali[qg]' => 'balances', 'deyisikli[ky]' => 'changes', 'smeta' => 'estimates', 'techizatci' => 'suppliers'];

    /** What may follow them: people also say "borcu", "qalığından", "dəyişiklikləri" and "smetaları", but "Borçalı" is a name. */
    private const ENDINGS = '(l[ae]r)?([iu]|s[iu]|[iu]?[mn]|[iu]?[mn][iu]z)?(n?[iuae]|y[ae]|l[ae]|n?[iu]n|n?d[ae](n|k[iu])?)?(d[iu]r)?';

    private const HEADINGS = ['debts' => 'Borc', 'balances' => 'Qalıq', 'changes' => self::CHANGES, 'estimates' => 'Smetalar', 'suppliers' => 'Təchizatçılar'];

    private const CHANGES = 'Müqavilə dəyişiklikləri';

    /** @var list<string> */
    private array $words;

    /** @var list<string> the words without those that name a page */
    private array $rest;

    private ?string $page = null;

    /** @var Eloquent<int, Project> the person's own, by id: open ones first, then the newest */
    private Eloquent $projects;

    /** @var array<int, string> */
    private array $titles;

    public function __construct(private User $user, string $text)
    {
        $this->rest = $this->words = Text::words($text);
        foreach (self::PAGES as $name => $page) {
            $others = array_values(array_filter($this->rest, fn (string $word) => ! preg_match("/^{$name}".self::ENDINGS.'$/', $word)));
            if (count($others) < count($this->rest)) {
                $this->page ??= $page;
                $this->rest = $others;
            }
        }
        $this->projects = $user->visibleProjects()->with('customer')->orderByRaw("case when projects.status = 'closed' then 1 else 0 end")->orderByDesc('projects.id')->get()->keyBy('id');
        $this->titles = $this->projects->map(fn (Project $project) => $project->title())->all();
    }

    /** @return Collection<int, array{url: string, title: string, hint: string, value: ?string, here?: Kept, isShared?: bool, kept?: ?string}> what the words name: one page to open, or several to choose from */
    public function pages(): Collection
    {
        return $this->page && $this->rest ? $this->{$this->page}() : collect();
    }

    public function heading(): string
    {
        return self::HEADINGS[$this->page];
    }

    /** @return array<string, Collection<int, array{url: string, title: string, hint: string, value: ?string, stock?: string}>> what was found, by kind */
    public function everything(): array
    {
        return $this->look($this->words) ?: ($this->page ? $this->look($this->rest) : []);
    }

    private function look(array $words): array
    {
        return $words === [] ? [] : array_filter([
            'Layihələr' => $this->projects->filter(fn (Project $project) => self::fits($words, "{$project->title()} {$project->customer->name} {$project->address}"))->map(fn (Project $project) => $this->projectRow($project))->values(),
            'Tenderlər' => $this->tenders($words),
            'Smeta mövqeləri' => $this->positions($words)->map($this->positionRow(...)),
            'Təchizatçılar' => $this->suppliersLike($words, fn (Supplier $supplier) => "{$supplier->name} {$supplier->voen} {$supplier->categories}"),
            'Ustalar və podratçılar' => $this->performers($words),
            'Texnika' => $this->machines($words),
            'İnvoyslar' => $this->invoices($words),
            'Material sifarişləri' => $this->requests($words),
            self::CHANGES => $this->changeRequests($words),
        ], fn (Collection $rows) => $rows->isNotEmpty());
    }

    /** For what there is little of. */
    private static function fits(array $words, string $text): bool
    {
        $text = Text::fold($text);

        return collect($words)->every(fn (string $word) => str_contains($text, $word));
    }

    /** To each those debts that the page shows him: the estimator who sees prices has nothing but the masters. */
    private function debts(): Collection
    {
        $isCash = $this->user->seesCash();

        return ($isCash ? $this->suppliersLike($this->rest, fn (Supplier $supplier) => "{$supplier->name} {$supplier->voen}", '#hesablasma') : collect())
            ->concat($this->user->seesWages() ? $this->performers($this->rest, byName: true) : [])
            ->concat($isCash ? $this->projects->filter(fn (Project $project) => self::fits($this->rest, $project->title()))->map(fn (Project $project) => $this->projectRow($project, '#maliyye')) : []);
    }

    private function suppliers(): Collection
    {
        return $this->suppliersLike($this->rest, fn (Supplier $supplier) => "{$supplier->name} {$supplier->voen}");
    }

    private function suppliersLike(array $words, callable $text, string $place = ''): Collection
    {
        return $this->user->seesPurchases() ? Supplier::orderBy('name')->get()->toBase()->filter(fn (Supplier $supplier) => self::fits($words, $text($supplier)))->values()
            ->map(fn (Supplier $supplier) => ['url' => route('suppliers.show', $supplier->id).$place, 'title' => $supplier->name, 'hint' => (string) $supplier->categories, 'value' => $supplier->phone]) : collect();
    }

    /** @param bool $byName  not by what they do: "borc metal" means the supplier, not everybody who works with metal. A phone says who is meant, however it is written */
    private function performers(array $words, bool $byName = false): Collection
    {
        $text = implode(' ', $words);
        $isAny = ! $byName || Performer::digits($text) !== null;

        return $this->user->seesWorkers() ? Performer::matching($text)->with('crew')->get()->toBase()
            ->filter(fn (Performer $performer) => $isAny || self::fits($words, Performer::KINDS[$performer->kind]." {$performer->name} {$performer->phone}"))->values()
            ->map(fn (Performer $performer) => ['url' => route('performers.show', $performer->id), 'title' => $performer->name, 'hint' => $performer->trade(), 'value' => $performer->phone]) : collect();
    }

    /** Whoever looks for a machine wants to know where it is. */
    private function machines(array $words): Collection
    {
        $found = $this->user->seesWorkers() ? Machine::matching(implode(' ', $words))->get()->toBase() : collect();
        [$whose, $places] = [Machines::whose($found), Machine::places($found->pluck('id')->all(), $this->user)];

        return $found->map(fn (Machine $machine) => ['url' => route('machines.show', $machine->id), 'title' => $machine->title(), 'hint' => $whose[$machine->id], 'value' => $places[$machine->id] ?? Machine::NOWHERE]);
    }

    private function estimates(): Collection
    {
        return Estimate::whereIn('project_id', $this->projects->keys())->orderBy('id')->get()->toBase()
            ->filter(fn (Estimate $estimate) => self::fits($this->rest, "{$this->projects[$estimate->project_id]->title()} {$estimate->number}"))
            ->sortBy(fn (Estimate $estimate) => $this->projects->keys()->search($estimate->project_id))->values()
            ->map(fn (Estimate $estimate) => ['url' => route('estimates.show', $estimate->id), 'title' => "Smeta {$estimate->number}", 'hint' => $this->projects[$estimate->project_id]->title(), 'value' => $estimate->dated_on?->format('d.m.Y')]);
    }

    /** The list of a project says what waits and what the contract is now. A number alone is that of a request, and not a part of the code of a project. */
    private function changes(): Collection
    {
        if (! $this->user->seesChanges()) {
            return collect();
        }
        if (preg_match('/^\d{1,9}$/', implode(' ', $this->rest), $number)) {
            return $this->changeRows(Change::visibleTo($this->user)->where('number', (int) $number[0]));
        }

        return $this->projects->filter(fn (Project $project) => self::fits($this->rest, $project->title()))->map(fn (Project $project) => [...$this->projectRow($project), 'url' => route('changes', $project->id)])->values();
    }

    /** First among what has been in the store. Only if there is no such material, among all of them. */
    public function balances(): Collection
    {
        if (! $this->rest) {
            return collect();
        }
        $found = $this->positions($this->rest, moved: true);
        $found = $found->isNotEmpty() ? $found : $this->positions($this->rest, materials: true);
        $stock = $found->groupBy('project_id')->map(fn (Collection $items, int $project) => Supply::amounts($project, $items->map->ref()->all()))->reduce(fn (array $all, array $some) => $all + $some, []);
        $kept = Kept::of($found->pluck('project_id')->unique()->all(), $stock);
        // Whether several buildings need a material, only the buildings of its project tell.
        $this->projects->only($found->filter(fn (EstimateLine|ExtraMaterial $item) => ($kept[$item->ref()] ?? null)?->total()->isPositive())->pluck('project_id')->all())->loadMissing('sites');

        return $found->map(function (EstimateLine|ExtraMaterial $item) use ($kept) {
            $here = $kept[$item->ref()] ?? new Kept(new ItemStock);
            $isKept = $here->total()->isPositive();
            $isShared = $isKept && $this->projects[$item->project_id]->shares($item);

            return [
                ...$this->positionRow($item), 'url' => route('stock.item', [$item->project_id, $item->ref()]), 'value' => qty($here->stock->onHand())." {$item->unit}", 'isPlan' => false, 'stock' => null,
                'here' => $here, 'isShared' => $isShared, 'kept' => $isKept ? $here->inWords($isShared, $item->unit) : null,
            ];
        });
    }

    /**
     * Lines of the estimates and materials outside them.
     *
     * @param  bool  $materials  without work, which is never stored
     * @param  bool  $moved  only what has been in the store, even if it is not in the estimate any more
     * @return Collection<int, EstimateLine|ExtraMaterial> with project_id
     */
    private function positions(array $words, bool $materials = false, bool $moved = false): Collection
    {
        $inStore = fn (string $column, string $id) => StockMovement::selectRaw('1')->whereColumn($column, $id);
        $name = "(estimate_lines.name || ' ' || coalesce(spec, '') || ' ' || section)";
        // As EstimateLine::codeOf() shows it: 14 in the building B01 is B01-014. The zeros matter only if a number is looked for.
        $shown = "case when length(seq) < 3 and ltrim(seq, '0123456789') = '' then substr('00' || seq, length(seq)) else seq end";
        $code = fn (string $word) => "(sites.code || '-' || ".(preg_match('/\d/', $word) ? $shown : 'seq').')';
        $found = collect();
        // The open projects stand first, so the closed ones are looked through only if those have too little.
        foreach ($this->projects->groupBy(fn (Project $project) => $project->isClosed(), preserveKeys: true) as $projects) {
            $query = DB::table('estimate_lines')->join('estimates', 'estimates.id', '=', 'estimate_lines.estimate_id')->join('sites', 'sites.id', '=', 'estimate_lines.site_id')
                ->whereIn('estimates.project_id', $projects->keys())
                ->when(! $moved, fn (Builder $query) => $query->whereNull('removed_in'))
                ->when($materials, fn (Builder $query) => $query->where('kind', '!=', 'work'))
                ->when($moved, fn (Builder $query) => $query->whereExists($inStore('estimate_line_id', 'estimate_lines.id')))
                ->orderByDesc('estimates.project_id')->orderBy('estimate_lines.estimate_id')->orderBy('estimate_lines.position')->orderBy('estimate_lines.id')->limit(self::SHOWN + 1 - $found->count());
            $this->narrow($query, $words, fn (Builder $query, string $word) => $query->orWhereRaw(...Words::in($name, $word))->orWhereRaw(...Words::in($code($word), $word)), $this->orOfProject('estimates.project_id'));
            $found = $found->union($query->pluck('estimates.project_id', 'estimate_lines.id'));
            if ($found->count() > self::SHOWN) {
                break;
            }
        }
        $lines = EstimateLine::with(['site', 'estimate'])->findMany($found->keys())->keyBy('id');
        $extra = "((select code from sites where sites.id = extra_materials.site_id) || '-ƏM' || extra_materials.id || ' ' || name)";
        $extras = $this->narrow(ExtraMaterial::visibleTo($this->user)->with('site'), $words, fn (Builder $query, string $word) => $query->orWhereRaw(...Words::in($extra, $word)), $this->orOfProject('project_id'))
            ->whereIn('project_id', $this->projects->keys())->when($moved, fn (Builder $query) => $query->whereExists($inStore('extra_material_id', 'extra_materials.id')))->orderByDesc('id')->limit(self::SHOWN + 1 - $found->count())->get();

        return $found->map(fn (int $project, int $id) => $lines[$id]->setAttribute('project_id', $project))->values()->concat($extras);
    }

    /**
     * Every word is there, and at least one of them is about the thing itself, not only about its project.
     *
     * @param  callable(Builder, string): Builder  $orHas  adds, with "or", where the thing itself may have the word
     * @param  callable(Builder, string): Builder  $orOfProject  adds the name of its project
     */
    private function narrow(Builder $query, array $words, callable $orHas, callable $orOfProject): Builder
    {
        if (count($words) === 1) {
            return $query->where(fn (Builder $query) => $orHas($query, $words[0]));
        }
        foreach ($words as $word) {
            $query->where(fn (Builder $query) => $orOfProject($orHas($query, $word), $word));
        }
        // A word that is in the name of no project is about the thing itself already.
        $ofProjects = collect($words)->every(fn (string $word) => Words::named($this->titles, $word) !== []);

        return $ofProjects ? $query->where(fn (Builder $query) => array_map(fn (string $word) => $orHas($query, $word), $words)) : $query;
    }

    private function orOfProject(string $column): callable
    {
        return fn (Builder $query, string $word) => $query->orWhereIntegerInRaw($column, Words::named($this->titles, $word));
    }

    private function projectRow(Project $project, string $place = ''): array
    {
        return ['url' => route('projects.show', $project->id).$place, 'title' => $project->title(), 'hint' => collect([$project->customer->name, $project->address])->filter()->implode(', '), 'value' => Project::STATUSES[$project->status]];
    }

    /** They are no projects yet, so nothing else of them is looked through. */
    private function tenders(array $words): Collection
    {
        return $this->user->visibleProjects(tenders: true)->whereIn('projects.status', array_keys(Project::TENDERS))->with(['customer', 'tender'])->orderBy('projects.status', 'desc')->orderByDesc('projects.id')->get()
            ->filter(fn (Project $project) => self::fits($words, "{$project->title()} {$project->customer->name} {$project->address} {$project->tender->number}"))->load(['offers', 'estimates'])->toBase()->values()
            ->map(fn (Project $project) => ['url' => $project->url(), 'title' => $project->title(), 'hint' => collect([$project->customer->name, $project->tender->number])->filter()->implode(', '), 'value' => Tender::STATUSES[$project->tender->state()]]);
    }

    private function positionRow(EstimateLine|ExtraMaterial $item): array
    {
        $stock = $item instanceof ExtraMaterial || $item->kind !== 'work' ? route('stock.item', [$item->project_id, $item->ref()]) : null;

        return [
            'url' => $item instanceof EstimateLine ? route('estimates.show', [$item->estimate_id, 'q' => $item->code()]) : $stock, 'stock' => $item instanceof EstimateLine ? $stock : null,
            'title' => "{$item->code()} {$item->name}", 'hint' => "{$this->projects[$item->project_id]->title()}, {$item->hint()}",
            'value' => $item instanceof EstimateLine ? qty($item->quantity)." {$item->unit}" : $item->unit, 'isPlan' => $item instanceof EstimateLine,
        ];
    }

    private function invoices(array $words): Collection
    {
        if (! $this->user->seesMoney()) {
            return collect();
        }
        $rows = new InvoiceRows($this->user);
        $title = Text::fold(Invoice::called(''));
        $found = $this->narrow($rows->query()->with('supplier'), $words, fn (Builder $query, string $word) => str_contains($title, $word) ? $query->orWhereRaw('1 = 1') : $rows->orHas($query, $word), $rows->orOfProject(...))->limit(self::SHOWN + 1)->get();
        $projects = $rows->projects($found->modelKeys());

        return $found->toBase()->map(fn (Invoice $invoice) => [
            'url' => route('invoices.show', $invoice->id), 'title' => $invoice->title(), 'value' => null,
            'hint' => collect([$invoice->supplier->name, $invoice->dated_on->format('d.m.Y'), $projects[$invoice->id] ?? null])->filter()->implode(', '),
        ]);
    }

    /** A request has no name of its own: it is known by its number, its author and what it asks for. */
    private function requests(array $words): Collection
    {
        if (! $this->user->seesRequests()) {
            return collect();
        }
        $title = "('".rtrim(MaterialRequest::called(0), '0')."' || number)";
        $authors = User::pluck('full_name', 'id')->all();
        $asked = fn (string $word) => DB::table('material_request_lines')->select('request_id')->where('status', '!=', 'cancelled')->where(fn (Builder $query) => $query
            ->whereIn('estimate_line_id', DB::table('estimate_lines')->select('id')->where('kind', '!=', 'work')->whereRaw(...Words::in("(name || ' ' || coalesce(spec, ''))", $word)))
            ->orWhereIn('extra_material_id', DB::table('extra_materials')->select('id')->whereRaw(...Words::in('name', $word))));
        $orHas = fn (Builder $query, string $word) => $query->orWhereRaw(...Words::in($title, $word))->orWhereIntegerInRaw('user_id', Words::named($authors, $word))->orWhereIn('id', $asked($word));
        $found = $this->narrow(MaterialRequest::visibleTo($this->user)->with('user'), $words, $orHas, $this->orOfProject('project_id'))->orderByDesc('id')->limit(self::SHOWN + 1)->get();
        $materials = DB::table('material_request_lines as lines')->leftJoin('estimate_lines', 'estimate_lines.id', '=', 'lines.estimate_line_id')->leftJoin('extra_materials', 'extra_materials.id', '=', 'lines.extra_material_id')
            ->where('lines.status', '!=', 'cancelled')->whereIntegerInRaw('lines.request_id', $found->modelKeys())->orderBy('lines.id')->selectRaw('lines.request_id, coalesce(estimate_lines.name, extra_materials.name) as name')->get()->groupBy('request_id');

        return $found->toBase()->map(fn (MaterialRequest $request) => [
            'url' => route('requests.show', $request->id), 'title' => $request->title(), 'value' => MaterialRequest::STATUSES[$request->status],
            'hint' => collect([$this->projects[$request->project_id]->title(), $request->user->full_name, ($request->sent_at ?? $request->created_at)->format('d.m.Y')])->concat($materials->get($request->id, collect())->take(3)->pluck('name'))->implode(', '),
        ]);
    }

    /** What is to be changed in the contract: known by its number, by who has written it and by what it says. */
    private function changeRequests(array $words): Collection
    {
        if (! $this->user->seesChanges()) {
            return collect();
        }
        $authors = User::pluck('full_name', 'id')->all();
        $title = "('".rtrim(Change::called(0), '0')."' || number || ' ' || what)";
        $orHas = fn (Builder $query, string $word) => $query->orWhereRaw(...Words::in($title, $word))->orWhereIntegerInRaw('user_id', Words::named($authors, $word));

        return $this->changeRows($this->narrow(Change::visibleTo($this->user), $words, $orHas, $this->orOfProject('project_id')));
    }

    private function changeRows(Builder $found): Collection
    {
        return $found->with('user')->orderByDesc('id')->limit(self::SHOWN + 1)->get()->toBase()->map(fn (Change $change) => [
            'url' => route('changes.show', $change->id), 'title' => $change->title(), 'value' => Change::STATUSES[$change->status],
            'hint' => collect([$this->projects[$change->project_id]->title(), $change->user->full_name, $change->created_at->format('d.m.Y'), Str::limit($change->what, 100)])->implode(', '),
        ]);
    }
}
