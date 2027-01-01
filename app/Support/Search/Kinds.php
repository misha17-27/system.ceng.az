<?php

namespace App\Support\Search;

use App\Models\Account;
use App\Models\Approval;
use App\Models\Change;
use App\Models\Contract;
use App\Models\Customer;
use App\Models\DailyReport;
use App\Models\Drawing;
use App\Models\Estimate;
use App\Models\EstimateLine;
use App\Models\Expense;
use App\Models\ExtraMaterial;
use App\Models\Invoice;
use App\Models\Machine;
use App\Models\MaterialRequest;
use App\Models\MoneyOperation;
use App\Models\Offer;
use App\Models\Performer;
use App\Models\Preparation;
use App\Models\Project;
use App\Models\PurchaseOrder;
use App\Models\Receipt;
use App\Models\ScheduleTask;
use App\Models\Site;
use App\Models\SiteVisit;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\Task;
use App\Models\Tender;
use App\Models\Transfer;
use App\Models\User;
use App\Support\Labour\Machines;
use App\Support\Money\InvoiceRows;
use App\Support\Supply\Items;
use App\Support\Supply\ItemStock;
use App\Support\Supply\Kept;
use App\Support\Supply\Supply;
use App\Support\Text;
use App\Support\Words;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Database\Eloquent\Collection as Eloquent;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * All that can be found, one function for each kind of things. To each person only what the pages behind it show him. Sums of money never get here:
 * they are on the pages the search leads to, and those check the rights again.
 */
class Kinds
{
    /** In the order in which they are shown: first what has a name, then the papers. */
    public const HEADINGS = [
        'debts' => 'Borc', 'settlements' => 'Sifarişçilərlə hesablaşma', 'balances' => 'Qalıq', 'estimates' => 'Smetalar',
        'projects' => 'Layihələr', 'tenders' => 'Tenderlər', 'sites' => 'Binalar', 'contracts' => 'Müqavilələr', 'offers' => 'Qiymət təklifləri', 'positions' => 'Smeta mövqeləri',
        'suppliers' => 'Təchizatçılar', 'performers' => 'Ustalar və podratçılar', 'machines' => 'Texnika', 'customers' => 'Sifarişçilər', 'staff' => 'Əməkdaşlar', 'cash' => 'Kassa və bank',
        'works' => 'İş qrafiki', 'tasks' => 'Tapşırıqlar', 'preparations' => 'Hazırlıq işləri', 'reports' => 'Gündəlik hesabatlar', 'invoices' => 'İnvoyslar', 'unpaid' => 'Ödənilməmiş invoyslar', 'overdue' => 'Vaxtı keçmiş invoyslar', 'payments' => 'Ödənişlər', 'expenses' => 'Əlavə xərclər',
        'requests' => 'Material sifarişləri', 'orders' => 'Təchizatçıya sifarişlər', 'receipts' => 'Qəbullar', 'transfers' => 'Binalar arası köçürmə', 'changes' => 'Müqavilə dəyişiklikləri',
        'approvals' => 'Sifarişçinin təsdiqi', 'drawings' => 'Cizgilər', 'visits' => 'Əraziyə baxış',
    ];

    /** Who may see them: the same rights that open their pages. Whoever searches sees the projects, the estimates and the store. Debts are of several kinds, and each of those asks for itself. */
    private const RIGHTS = [
        'tenders' => 'see-tenders', 'offers' => 'see-tenders', 'contracts' => 'see-contracts', 'suppliers' => 'see-purchases', 'performers' => 'see-workers', 'machines' => 'see-workers', 'customers' => 'edit-projects',
        'cash' => 'see-cash', 'settlements' => 'see-settlements', 'works' => 'see-schedule', 'tasks' => 'see-tasks', 'preparations' => 'see-preparations', 'reports' => 'see-reports', 'invoices' => 'see-money', 'unpaid' => 'see-money', 'overdue' => 'see-money', 'payments' => 'see-money', 'expenses' => 'see-money',
        'requests' => 'see-requests', 'orders' => 'see-purchases', 'receipts' => 'see-stock', 'transfers' => 'see-stock', 'changes' => 'see-changes', 'approvals' => 'see-approvals', 'drawings' => 'check-drawings',
        'visits' => 'see-preparations', 'balances' => 'see-stock', 'estimates' => 'see-estimates',
    ];

    /** What has a name that people give it. The word of a section may be a part of it: "Smeta lövhəsi", "Yük maşını", "Anbar binası". */
    public const NAMES = ['projects', 'tenders', 'positions', 'suppliers', 'performers', 'machines', 'customers', 'cash', 'works', 'tasks', 'preparations', 'expenses'];

    /** What has a day of its own. Of the others nobody can say that there is nothing on a day. */
    public const DATED = ['contracts', 'works', 'tasks', 'preparations', 'reports', 'invoices', 'unpaid', 'overdue', 'payments', 'expenses', 'requests', 'orders', 'receipts', 'transfers', 'changes', 'drawings', 'visits'];

    /** @var Eloquent<int, Project> the person's own, by id: open ones first, then the newest */
    public readonly Eloquent $projects;

    /** @var array<int, string> */
    private array $titles;

    /** @var array<string, array<int, string>> names that several kinds need, by id */
    private array $names = [];

    /** @var array<string, list<array{list<string>, Collection}>> by kind: the words that were looked for already, and what was found */
    private array $asked = [];

    /** @var array<string, bool> see tells() */
    private array $tells = [];

    /** Nothing was found with all the words, so other sets of them follow. From now on each word of a set is looked for alone first: most words are nowhere, and then no set with them is anywhere. */
    public bool $isRepeated = false;

    public function __construct(private User $user)
    {
        $this->projects = $user->visibleProjects()->with('customer')->orderByRaw("case when projects.status = 'closed' then 1 else 0 end")->orderByDesc('projects.id')->get()->keyBy('id');
        $this->titles = $this->projects->map(fn (Project $project) => $project->title())->all();
    }

    /**
     * @param  list<string>  $words  of Phrase
     * @param  bool  $isNamed  the person has said what kind of thing it is: then the name of a project is enough, and a paper is also found by the materials in it
     * @return Collection<int, array{url: string, title: string, hint: string, value: ?string, stock?: ?string, isPlan?: bool, here?: Kept, isShared?: bool, kept?: ?string}>
     */
    public function find(string $kind, array $words, bool $isNamed = false): Collection
    {
        if (! $this->may($kind)) {
            return collect();
        }
        $key = $kind.($isNamed ? ' by name' : '');
        foreach ($this->asked[$key] ?? [] as [$asked, $found]) {
            // The same words, or some more: what has all of them has also some of them.
            if ($asked === $words || $found->isEmpty() && array_diff($asked, $words) === [] && array_filter($asked, $this->tells(...))) {
                return $found;
            }
        }
        foreach ($this->isRepeated && count($words) > 1 ? array_filter($words, $this->tells(...)) : [] as $word) {
            if ($this->find($kind, [$word], $isNamed)->isEmpty()) {
                return collect();
            }
        }
        $found = $this->{$kind}($words, $isNamed);
        $this->asked[$key][] = [$words, $found];

        return $found;
    }

    /** Whether the word alone finds all that it finds together with others. A number alone is only the number of a paper, and the name of a project alone finds none of its papers. */
    private function tells(string $word): bool
    {
        return $this->tells[$word] ??= preg_match('/\p{L}/u', $word) && Words::named([...$this->withTenders(), ...$this->buildings()], $word) === [];
    }

    /** Whether anything of this kind is open to the person. */
    public function may(string $kind): bool
    {
        $rights = $kind === 'debts' ? ['see-cash', 'see-wages'] : (array) (self::RIGHTS[$kind] ?? []);

        return isset(self::HEADINGS[$kind]) && ($rights === [] || Gate::forUser($this->user)->any($rights));
    }

    /**
     * @param  list<string>  $words
     * @param  list<string>  $kinds
     * @return array<string, Collection> by kind, only those of which something was found
     */
    public function among(array $kinds, array $words): array
    {
        return $words === [] ? [] : array_filter(array_combine($kinds, array_map(fn (string $kind) => $this->find($kind, $words), $kinds)), fn (Collection $rows) => $rows->isNotEmpty());
    }

    /** @return list<string> what is looked through if nobody has said what kind of thing is meant */
    public static function all(): array
    {
        return array_values(array_diff(array_keys(self::HEADINGS), ['debts', 'settlements', 'balances', 'estimates', 'offers', 'unpaid', 'overdue']));
    }

    /** @return Eloquent<int, Project> those that the words name */
    public function called(array $words): Eloquent
    {
        return $this->projects->filter(fn (Project $project) => self::fits($words, $project->title()));
    }

    /** @return Eloquent<int, Project> those with a building that the words name */
    public function withBuilding(array $words): Eloquent
    {
        $found = array_filter($this->buildings(), fn (string $name, int $id) => self::fits($words, "{$name} {$this->titles[$this->siteOf[$id]]}"), ARRAY_FILTER_USE_BOTH);

        return $this->projects->only(array_values(array_unique(array_intersect_key($this->siteOf, $found))));
    }

    /** Whether the two words stand side by side in a name that the person may see: "Yeni Yasamal", "Kiçik zal", "Xəzər Material". Only the last word of a name takes an ending. */
    public function isName(string $first, string $second): bool
    {
        $this->beside ??= preg_replace('/[^\p{L}\p{N}|]+/u', ' ', Text::fold('| '.implode(' | ', [
            ...$this->projects->map(fn (Project $project) => "{$project->title()} {$project->customer->name} {$project->address}"), ...$this->withTenders(), ...$this->buildings(),
            ...$this->may('suppliers') ? $this->named('suppliers') : [], ...$this->may('performers') ? $this->named('performers') : [],
        ])));

        return collect([$second, ...Phrase::stems($second)])->contains(fn (string $form) => Words::has($this->beside, " {$first} {$form}"));
    }

    /** @param list<string> $words  whether they are the name of a master, and not what he does */
    public function isMaster(array $words): bool
    {
        $has = fn (string $name) => collect($words)->every(fn (string $word) => collect([$word, ...Phrase::stems($word)])->contains(fn (string $form) => Words::has(' '.Text::fold($name), " {$form}")));

        return $words !== [] && $this->may('performers') && collect($this->named('performers'))->contains($has);
    }

    /** All names in one text, see isName(). */
    private ?string $beside = null;

    /** For what there is little of. */
    private static function fits(array $words, string $text): bool
    {
        $text = Text::fold($text);

        return collect($words)->every(fn (string $word) => Words::has($text, $word));
    }

    private function projects(array $words): Collection
    {
        return $this->projects->filter(fn (Project $project) => self::fits($words, "{$project->title()} {$project->customer->name} {$project->address}"))->map(fn (Project $project) => $this->projectRow($project))->values()->toBase();
    }

    /** To each those debts that the page shows him: the estimator who sees prices has nothing but the masters. */
    /** What a customer owes and has paid, for all his projects that the person sees. */
    private function settlements(array $words): Collection
    {
        return $this->projects->toBase()->pluck('customer')->unique('id')->filter(fn (Customer $customer) => self::fits($words, $customer->name))->values()
            ->map(fn (Customer $customer) => ['url' => route('summary.customers', ['sifarisci' => $customer->id]), 'title' => $customer->name, 'hint' => '', 'value' => null]);
    }

    private function debts(array $words): Collection
    {
        $isCash = $this->user->seesCash();

        return ($isCash ? $this->suppliers($words, true, '#hesablasma') : collect())
            ->concat($this->user->seesWages() ? $this->performers($words, byName: true) : [])
            ->concat($isCash ? $this->called($words)->map(fn (Project $project) => $this->projectRow($project, '#maliyye')) : []);
    }

    /** Whoever says that it is a supplier means the name. A word alone may be what they sell. */
    private function suppliers(array $words, bool $isNamed = false, string $place = ''): Collection
    {
        return Supplier::orderBy('name')->get()->toBase()->filter(fn (Supplier $supplier) => self::fits($words, "{$supplier->name} {$supplier->voen}".($isNamed ? '' : " {$supplier->categories}")))->values()
            ->map(fn (Supplier $supplier) => ['url' => route('suppliers.show', $supplier->id).$place, 'title' => $supplier->name, 'hint' => (string) $supplier->categories, 'value' => $supplier->phone]);
    }

    /** @param bool $byName  not by what they do: "borc metal" means the supplier, not everybody who works with metal. A phone says who is meant, however it is written */
    private function performers(array $words, bool $isNamed = false, bool $byName = false): Collection
    {
        $text = implode(' ', $words);
        $isAny = ! $byName || Performer::digits($text) !== null;

        return Performer::matching($text)->with('crew')->when($isAny, fn (Builder $query) => $query->limit(Search::SHOWN + 1))->get()->toBase()
            ->filter(fn (Performer $performer) => $isAny || self::fits($words, Performer::KINDS[$performer->kind]." {$performer->name} {$performer->phone}"))->values()
            ->map(fn (Performer $performer) => ['url' => route('performers.show', $performer->id), 'title' => $performer->name, 'hint' => $performer->trade(), 'value' => $performer->phone]);
    }

    /** Whoever looks for a machine wants to know where it is. */
    private function machines(array $words): Collection
    {
        $found = Machine::matching(implode(' ', $words))->limit(Search::SHOWN + 1)->get()->toBase();
        [$whose, $places] = [Machines::whose($found), Machine::places($found->pluck('id')->all(), $this->user)];

        return $found->map(fn (Machine $machine) => ['url' => route('machines.show', $machine->id), 'title' => $machine->title(), 'hint' => "{$whose[$machine->id]}. ".($places[$machine->id] ?? Machine::NOWHERE), 'value' => null]);
    }

    private function estimates(array $words): Collection
    {
        $all = Estimate::whereIn('project_id', $this->projects->keys())->orderBy('id')->get()->toBase();
        $found = $all->filter(fn (Estimate $estimate) => self::fits($words, "{$this->projects[$estimate->project_id]->title()} {$estimate->number}"));

        return ($found->isNotEmpty() ? $found : $all->whereIn('project_id', $this->withBuilding($words)->modelKeys()))
            ->sortBy(fn (Estimate $estimate) => $this->projects->keys()->search($estimate->project_id))->values()
            ->map(fn (Estimate $estimate) => ['url' => route('estimates.show', $estimate->id), 'title' => "Smeta {$estimate->number}", 'hint' => $this->projects[$estimate->project_id]->title(), 'value' => $estimate->dated_on?->format('d.m.Y')]);
    }

    /** First among what has been in the store. Only if there is no such material, among all of them. */
    private function balances(array $words): Collection
    {
        if (! $words) {
            return collect();
        }
        $found = $this->lines($words, moved: true);
        $found = $found->isNotEmpty() ? $found : $this->lines($words, materials: true);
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

    private function positions(array $words): Collection
    {
        return $this->lines($words)->map($this->positionRow(...));
    }

    /**
     * Lines of the estimates and materials outside them.
     *
     * @param  bool  $materials  without work, which is never stored
     * @param  bool  $moved  only what has been in the store, even if it is not in the estimate any more
     * @param  list<int>  $sites  only what lies in these places
     * @return Collection<int, EstimateLine|ExtraMaterial> with project_id
     */
    private function lines(array $words, bool $materials = false, bool $moved = false, array $sites = []): Collection
    {
        $inStore = fn (string $column, string $id) => StockMovement::selectRaw('1')->whereColumn($column, $id);
        $found = collect();
        // What is neither in the name of the project nor in the code has to be in the line itself.
        $isNowhere = fn (string $word) => ! $this->isCalled($word) && preg_match('/^\p{L}+$/u', $word) && ! Words::named([...$this->titles, ...$this->buildings()], $word);
        // The open projects stand first, so the closed ones are looked through only if those have too little.
        foreach (collect($words)->contains($isNowhere) ? [] : $this->projects->groupBy(fn (Project $project) => $project->isClosed(), preserveKeys: true) as $projects) {
            $query = DB::table('estimate_lines')->join('estimates', 'estimates.id', '=', 'estimate_lines.estimate_id')->join('sites', 'sites.id', '=', 'estimate_lines.site_id')
                ->whereIn('estimates.project_id', $projects->keys())
                ->when(! $moved, fn (Builder $query) => $query->whereNull('removed_in'))
                ->when($materials, fn (Builder $query) => $query->where('kind', '!=', 'work'))
                ->when($moved, fn (Builder $query) => $query->whereExists($inStore('estimate_line_id', 'estimate_lines.id')))
                ->when($sites, fn (Builder $query) => $query->whereIntegerInRaw('estimate_lines.site_id', $sites))
                ->orderByDesc('estimates.project_id')->orderBy('estimate_lines.estimate_id')->orderBy('estimate_lines.position')->orderBy('estimate_lines.id')->limit(Search::SHOWN + 1 - $found->count());
            $this->narrow($query, $words, Items::orCalled(...), $this->orOfProject('estimates.project_id'));
            $found = $found->union($query->pluck('estimates.project_id', 'estimate_lines.id'));
            if ($found->count() > Search::SHOWN) {
                break;
            }
        }
        $lines = EstimateLine::with(['site', 'estimate'])->findMany($found->keys())->keyBy('id');
        $extras = $this->narrow(ExtraMaterial::visibleTo($this->user)->with('site'), $words, fn (Builder $query, string $word) => Items::orCalled($query, $word, isExtra: true), $this->orOfProject('project_id'))
            ->whereIn('project_id', $this->projects->keys())->when($moved, fn (Builder $query) => $query->whereExists($inStore('extra_material_id', 'extra_materials.id')))
            ->when($sites, fn (Builder $query) => $query->whereIntegerInRaw('site_id', $sites))->orderByDesc('id')->limit(Search::SHOWN + 1 - $found->count())->get();

        $found = $found->map(fn (int $project, int $id) => $lines[$id]->setAttribute('project_id', $project))->values()->concat($extras);
        [$places, $others] = $sites || $found->isNotEmpty() ? [[], []] : $this->withoutBuilding($words);

        return $places && $others ? $this->lines($others, $materials, $moved, $places) : $found;
    }

    /** "Əsas korpusda sement": no line has the name of its building, and what several buildings need lies in the common place of their project. @return array{list<int>, list<string>} both places, and the words that do not name the building */
    private function withoutBuilding(array $words): array
    {
        $called = array_filter(array_map(fn (string $word) => array_keys(array_filter($this->buildings(), fn (string $name) => Words::has(' '.Text::fold($name), " {$word}"))), array_combine($words, $words)));
        $projects = array_intersect_key($this->siteOf, array_flip($called ? array_intersect(...array_values($called)) : []));

        return [array_keys($projects + array_intersect($this->common, $projects)), array_values(array_filter($words, fn (string $word) => ! isset($called[$word])))];
    }

    /**
     * Every word is there, and at least one of them is about the thing itself, not only about its project.
     *
     * @param  callable(Builder, string): Builder  $orHas  adds, with "or", where the thing itself may have the word
     * @param  callable(Builder, string): Builder  $orOfProject  adds the name of its project
     * @param  bool  $isNamed  the project alone is enough: "Məktəbin invoysları"
     * @param  ?callable(Builder, string): Builder  $orIs  adds where the thing itself is called by this number
     */
    private function narrow(Builder $query, array $words, callable $orHas, callable $orOfProject, bool $isNamed = false, ?callable $orIs = null): Builder
    {
        if (count($words) === 1 && ctype_digit($words[0]) && $isNamed) {
            // "Sifariş 3" is the third one, and not everything of the project "Məktəb 3".
            return $query->where(fn (Builder $query) => ($orIs ?? $orHas)($query, $words[0]));
        }
        if ($isNamed) {
            // What is called so itself comes before everything that there is in a project with such a name.
            $own = $this->narrow(clone $query, $words, $orHas, $orOfProject);
            if ((clone $own)->reorder()->exists()) {
                return $own;
            }
        } elseif (count($words) === 1) {
            return $query->where(fn (Builder $query) => $orHas($query, $words[0]));
        }
        // The longest word is the rarest. Where it is not, the database does not look for the others.
        usort($words, fn (string $one, string $other) => strlen($other) <=> strlen($one));
        foreach ($words as $word) {
            $query->where(fn (Builder $query) => $orOfProject($orHas($query, $word), $word));
        }
        // A word that is in the name of no project is about the thing itself already.
        $ofProjects = ! $isNamed && collect($words)->every(fn (string $word) => Words::named($this->titles, $word) !== []);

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

    private function unpaid(array $words): Collection
    {
        return $this->invoices($words, true, isOwed: true);
    }

    private function overdue(array $words): Collection
    {
        return $this->invoices($words, true, isOwed: true, isLate: true);
    }

    private function invoices(array $words, bool $isNamed = false, bool $isOwed = false, bool $isLate = false): Collection
    {
        $rows = new InvoiceRows($this->user);
        $query = $rows->query()->with('supplier')->when($isOwed, fn (Builder $query) => $query->whereIntegerInRaw('invoices.id', InvoiceRows::owed($rows->debts())))->when($isLate, fn (Builder $query) => $query->pastDue());
        $found = $this->narrow($query, $words, $rows->orHas(...), $rows->orOfProject(...), $isNamed)->limit(Search::SHOWN + 1)->get();
        $projects = $rows->projects($found->modelKeys());

        return $found->toBase()->map(fn (Invoice $invoice) => [
            'url' => route('invoices.show', $invoice->id), 'title' => $invoice->title(), 'value' => null,
            'hint' => collect([$invoice->supplier->name, $invoice->dated_on->format('d.m.Y'), $projects[$invoice->id] ?? null])->filter()->implode(', '),
        ]);
    }

    /** A request has no name of its own: it is known by its number, its author and what it asks for. */
    private function requests(array $words, bool $isNamed = false): Collection
    {
        $asked = fn (string $word) => $this->having('material_request_lines', $word)->select('request_id')->where('status', '!=', 'cancelled');
        $orHas = fn (Builder $query, string $word) => self::orOnDay(self::orNumber($query, $word), $word, 'coalesce(sent_at, created_at)')->orWhereIntegerInRaw('user_id', Words::named($this->people(), $word))->orWhereIn('id', $asked($word));
        $found = $this->narrow(MaterialRequest::visibleTo($this->user)->with('user'), $words, $orHas, $this->orOfProject('project_id'), $isNamed, self::orNumber(...))->orderByDesc('id')->limit(Search::SHOWN + 1)->get();
        $materials = $this->materials('material_request_lines', 'request_id', $found->modelKeys(), fn (Builder $query) => $query->where('lines.status', '!=', 'cancelled'));

        return $found->toBase()->map(fn (MaterialRequest $request) => [
            'url' => route('requests.show', $request->id), 'title' => $request->title(), 'value' => MaterialRequest::STATUSES[$request->status],
            'hint' => collect([$this->titles[$request->project_id], $request->user->full_name, ($request->sent_at ?? $request->created_at)->format('d.m.Y')])->concat($materials->get($request->id, []))->implode(', '),
        ]);
    }

    /** What is to be changed in the contract: known by its number, by who has written it and by what it says. */
    private function changes(array $words, bool $isNamed = false): Collection
    {
        $orHas = fn (Builder $query, string $word) => self::orOnDay(self::orNumber($query, $word), $word, 'created_at')->orWhereRaw(...Words::in('what', $word))->orWhereIntegerInRaw('user_id', Words::named($this->people(), $word));

        return $this->narrow(Change::visibleTo($this->user), $words, $orHas, $this->orOfProject('project_id'), $isNamed, self::orNumber(...))->with('user')->orderByDesc('id')->limit(Search::SHOWN + 1)->get()->toBase()->map(fn (Change $change) => [
            'url' => route('changes.show', $change->id), 'title' => $change->title(), 'value' => Change::STATUSES[$change->status],
            'hint' => collect([$this->titles[$change->project_id], $change->user->full_name, $change->created_at->format('d.m.Y'), Str::limit($change->what, 100)])->implode(', '),
        ]);
    }

    /** People say the name of a building, and mean the project it is in. */
    private function sites(array $words): Collection
    {
        return collect($this->buildings())->filter(fn (string $name) => self::fits($words, $name))->keys()->take(Search::SHOWN + 1)
            ->map(fn (int $id) => ['url' => route('projects.show', $this->siteOf[$id]), 'title' => $this->buildings()[$id], 'hint' => $this->titles[$this->siteOf[$id]], 'value' => null]);
    }

    private function contracts(array $words): Collection
    {
        [$days, $names] = collect($words)->partition(Words::isOfDay(...))->map->values()->all();
        // "Müqavilə 3" is the one with this number, and has nothing to do with the project "Məktəb 3".
        $isNumber = count($words) === 1 && ctype_digit($words[0]);

        return Contract::whereIn('project_id', $this->projects->keys())->orderByDesc('id')->get()->toBase()
            ->filter(fn (Contract $contract) => self::fits($days->all(), "{$contract->number} ".$contract->dated_on?->format('d.m.Y'))
                && self::fits($names->all(), $contract->number.($isNumber ? '' : " {$this->titles[$contract->project_id]} {$contract->customer_name}")))->values()
            ->map(fn (Contract $contract) => ['url' => route('contracts.show', $contract->project_id), 'title' => $contract->title(), 'hint' => "{$this->titles[$contract->project_id]}, {$contract->customer_name}", 'value' => $contract->dated_on?->format('d.m.Y')]);
    }

    private function offers(array $words): Collection
    {
        return Offer::whereIn('project_id', $this->user->visibleProjects(tenders: true)->select('projects.id'))->with('project')->orderByDesc('id')->get()->toBase()
            ->filter(fn (Offer $offer) => self::fits($words, "{$offer->project->title()} {$offer->customer_name} {$offer->object_name} {$offer->tender_number}"))->values()
            ->map(fn (Offer $offer) => ['url' => route('offers.show', $offer->id), 'title' => $offer->title(), 'hint' => $offer->project->title(), 'value' => Offer::STATUSES[$offer->state()]]);
    }

    private function customers(array $words): Collection
    {
        return Customer::orderBy('name')->get()->toBase()->filter(fn (Customer $customer) => self::fits($words, "{$customer->name} {$customer->voen} {$customer->contact} {$customer->phone} {$customer->address}"))->values()
            ->map(fn (Customer $customer) => ['url' => route('customers.edit', $customer->id), 'title' => $customer->name, 'hint' => (string) $customer->contact, 'value' => $customer->phone]);
    }

    /** Whoever gives accounts finds everybody, with the phone. The others see who works on their projects, as the page of a project says it. */
    private function staff(array $words): Collection
    {
        $of = DB::table('project_user')->whereIntegerInRaw('project_id', $this->projects->keys())->orderByDesc('project_id')->get(['user_id', 'project_id'])->groupBy('user_id')->map->pluck('project_id');
        $may = fn (User $person) => $this->user->managesUsers() && $this->user->canEditUser($person);
        $found = User::with('roles')->when(! $this->user->managesUsers(), fn (Builder $query) => $query->whereIntegerInRaw('id', $of->keys()))->orderBy('full_name')->get()->toBase();

        return $found->filter(fn (User $person) => self::fits($words, "{$person->full_name} {$person->roleNames()} ".($may($person) ? "{$person->username} {$person->phone}" : '')) && ($may($person) || $of->has($person->id)))->values()
            ->map(fn (User $person) => [
                'url' => $may($person) ? route('users.edit', $person->id) : route('projects.show', $of[$person->id][0]), 'title' => $person->full_name, 'value' => $may($person) ? $person->phone : null,
                'hint' => collect([$person->roleNames()])->concat($of->get($person->id, collect())->take(3)->map(fn (int $project) => $this->titles[$project]))->implode(', '),
            ]);
    }

    private function cash(array $words): Collection
    {
        return Account::orderBy('id')->get()->toBase()->filter(fn (Account $account) => self::fits($words, $account->name))->values()
            ->map(fn (Account $account) => ['url' => route('cash'), 'title' => $account->name, 'hint' => '', 'value' => Account::KINDS[$account->kind]]);
    }

    /** As the schedule stands that has been approved. */
    private function works(array $words, bool $isNamed = false): Collection
    {
        $orHas = fn (Builder $query, string $word) => self::orOnDay($query, $word, 'starts_on', 'ends_on')->orWhereRaw(...Words::in("(title || ' ' || coalesce(executor, ''))", $word))
            ->orWhereIntegerInRaw('responsible_id', Words::named($this->people(), $word))
            ->orWhereIn('estimate_line_id', DB::table('estimate_lines')->select('id')->whereIntegerInRaw('site_id', Words::named($this->buildings(), $word)));
        $found = $this->narrow(ScheduleTask::visibleTo($this->user)->whereNull('removed_in')->with(['responsible', 'line.site']), $words, $orHas, $this->orOfProject('project_id'), $isNamed);

        return $found->orderByDesc('project_id')->orderBy('starts_on')->orderBy('id')->limit(Search::SHOWN + 1)->get()->toBase()->map(fn (ScheduleTask $task) => [
            'url' => route('schedule.show', $task->id), 'title' => $task->title, 'hint' => collect([
                $this->titles[$task->project_id], $task->line->site->name, $task->responsible?->full_name, $task->starts_on && $task->ends_on ? ScheduleTask::days($task->starts_on, $task->ends_on) : null,
            ])->filter()->implode(', '), 'value' => null,
        ]);
    }

    private function tasks(array $words, bool $isNamed = false): Collection
    {
        $orHas = fn (Builder $query, string $word) => self::orOnDay($query, $word, 'due_on')->orWhereRaw(...Words::in("(title || ' ' || coalesce(comment, ''))", $word))
            ->orWhereIntegerInRaw('assignee_id', Words::named($this->people(), $word))->orWhereIntegerInRaw('site_id', Words::named($this->buildings(), $word));
        $found = $this->narrow(Task::visibleTo($this->user)->with('assignee'), $words, $orHas, $this->orOfProject('project_id'), $isNamed);

        return $found->orderByRaw("case when status in ('new', 'working') then 0 else 1 end")->orderByDesc('id')->limit(Search::SHOWN + 1)->get()->toBase()->map(fn (Task $task) => [
            'url' => route('tasks.show', $task->id), 'title' => $task->title, 'hint' => collect([$this->titles[$task->project_id], $task->assignee?->full_name, $task->due_on?->format('d.m.Y')])->filter()->implode(', '), 'value' => Task::STATUSES[$task->state()],
        ]);
    }

    private function preparations(array $words, bool $isNamed = false): Collection
    {
        $orHas = fn (Builder $query, string $word) => self::orOnDay($query, $word, 'planned_on')->orWhereRaw(...Words::in("(title || ' ' || coalesce(resource, ''))", $word))->orWhereIntegerInRaw('responsible_id', Words::named($this->people(), $word));
        $found = $this->narrow(Preparation::visibleTo($this->user)->with('responsible'), $words, $orHas, $this->orOfProject('project_id'), $isNamed);

        return $found->orderByRaw("case when status in ('new', 'working') then 0 else 1 end")->orderByDesc('id')->limit(Search::SHOWN + 1)->get()->toBase()->map(fn (Preparation $work) => [
            'url' => route('preparations.show', $work->id), 'title' => $work->title, 'hint' => collect([$this->titles[$work->project_id], $work->responsible?->full_name, $work->planned_on?->format('d.m.Y')])->filter()->implode(', '), 'value' => Preparation::STATUSES[$work->state()],
        ]);
    }

    /** Known by its day, its building and its author; "beton hesabatı" also finds those that tell of concrete. */
    private function reports(array $words, bool $isNamed = false): Collection
    {
        $orHas = fn (Builder $query, string $word) => self::orOnDay($query, $word, 'work_date')->orWhereRaw(...Words::in("(coalesce(idle_reason, '') || ' ' || coalesce(plan_tomorrow, ''))", $word))
            ->orWhereIntegerInRaw('user_id', Words::named($this->people(), $word))->orWhereIntegerInRaw('site_id', Words::named($this->buildings(), $word))
            ->when($isNamed && ! Phrase::isDate($word), fn (Builder $query) => $query->orWhereIn('id', DB::table('report_works')->select('report_id')->whereIn('estimate_line_id', $this->linesCalled($word))));
        $found = $this->narrow(DailyReport::visibleTo($this->user)->with(['site', 'user']), $words, $orHas, $this->orOfProject('project_id'), $isNamed)->orderByDesc('work_date')->orderByDesc('id')->limit(Search::SHOWN + 1)->get();

        return $found->toBase()->map(fn (DailyReport $report) => [
            'url' => route('reports.show', $report->id), 'title' => $report->title(), 'hint' => "{$this->titles[$report->project_id]}, {$report->site->name}, {$report->user->full_name}", 'value' => DailyReport::STATUSES[$report->status],
        ]);
    }

    private function payments(array $words, bool $isNamed = false): Collection
    {
        $sellers = $this->named('suppliers');
        $orHas = fn (Builder $query, string $word) => self::orOnDay(self::orNumber($query, $word, 'id'), $word, 'happened_on')->orWhereRaw(...Words::in("coalesce(document, '')", $word))
            ->orWhereIntegerInRaw('supplier_id', Words::named($sellers, $word))
            ->when($this->user->seesWages(), fn (Builder $query) => $query->orWhereIn('performer_id', DB::table('performers')->select('id')->whereRaw(...Words::in('name', $word))))
            ->orWhereIn('id', DB::table('payment_allocations')->select('operation_id')->whereIn('expense_id', DB::table('expenses')->select('id')->whereRaw(...Words::in("coalesce(payee, '')", $word))))
            ->when($this->user->seesCash(), fn (Builder $query) => self::orSum($query, $word));
        $orOfProject = fn (Builder $query, string $word) => $query->orWhereIn('id', DB::table('payment_allocations')->select('operation_id')->whereIntegerInRaw('project_id', Words::named($this->titles, $word)));
        $found = $this->narrow(MoneyOperation::paymentsFor($this->user)->with(['supplier', 'performer', 'project', 'allocations.project', 'allocations.expense', 'reversal']), $words, $orHas, $orOfProject, $isNamed, $this->orNumberOrSum(...));

        return $found->orderByDesc('happened_on')->orderByDesc('id')->limit(Search::SHOWN + 1)->get()->toBase()->map(fn (MoneyOperation $payment) => [
            'url' => route('payments.show', $payment->id), 'title' => $payment->title(), 'hint' => $payment->about($this->user), 'value' => $payment->reversal ? 'Ləğv edilib' : $payment->happened_on->format('d.m.Y'),
        ]);
    }

    private function expenses(array $words, bool $isNamed = false): Collection
    {
        $orHas = fn (Builder $query, string $word) => self::orOnDay(self::orNumber($query, $word, 'id'), $word, 'spent_on')->orWhereRaw(...Words::in("coalesce(payee, '')", $word))
            ->orWhereIntegerInRaw('category_id', Words::named($this->named('expense_categories'), $word))->when($this->user->seesCash(), fn (Builder $query) => self::orSum($query, $word));
        $found = $this->narrow(Expense::visibleTo($this->user)->with('category'), $words, $orHas, $this->orOfProject('project_id'), $isNamed, $this->orNumberOrSum(...))->orderByDesc('spent_on')->orderByDesc('id')->limit(Search::SHOWN + 1)->get();

        return $found->toBase()->map(fn (Expense $expense) => [
            'url' => route('expenses.show', $expense->id), 'title' => $expense->title(), 'hint' => collect([$expense->payee, $expense->category?->name, $this->titles[$expense->project_id]])->filter()->implode(', '),
            'value' => $expense->cancelled_at ? 'Ləğv edilib' : $expense->spent_on->format('d.m.Y'),
        ]);
    }

    private function orders(array $words, bool $isNamed = false): Collection
    {
        $lines = fn (string $word) => DB::table('purchase_order_lines')->select('order_id')->whereIn('request_line_id', $this->having('material_request_lines', $word)->select('id'));
        $orHas = fn (Builder $query, string $word) => self::orOnDay(self::orNumber($query, $word), $word, 'ordered_at', 'expected_on')->orWhereIntegerInRaw('supplier_id', Words::named($this->named('suppliers'), $word))
            ->orWhereIntegerInRaw('user_id', Words::named($this->people(), $word))->when($isNamed && ! Phrase::isDate($word), fn (Builder $query) => $query->orWhereIn('id', $lines($word)));
        $mine = PurchaseOrder::whereIn('project_id', $this->projects->keys())->when(! $this->user->editsPurchases(), fn (Builder $query) => $query->whereNotNull('ordered_at'))->with('supplier');

        return $this->narrow($mine, $words, $orHas, $this->orOfProject('project_id'), $isNamed, self::orNumber(...))->orderByDesc('id')->limit(Search::SHOWN + 1)->get()->toBase()->map(fn (PurchaseOrder $order) => [
            'url' => route('orders.show', $order->id), 'title' => $order->title(), 'hint' => collect([$order->supplier->name, $order->ordered_at?->format('d.m.Y'), $this->titles[$order->project_id]])->filter()->implode(', '), 'value' => PurchaseOrder::STATUSES[$order->status],
        ]);
    }

    /** The foreman finds a delivery by its day and its waybill, and is not told who has brought it. */
    private function receipts(array $words, bool $isNamed = false): Collection
    {
        $sees = $this->user->seesPurchases();
        $orHas = fn (Builder $query, string $word) => self::orOnDay($query, $word, 'received_on')->orWhereRaw(...Words::in("coalesce(waybill_number, '')", $word))->orWhereIntegerInRaw('user_id', Words::named($this->people(), $word))
            ->when(preg_match('/^\d{1,9}$/', $word), fn (Builder $query) => $query->orWhere(fn (Builder $query) => $query->whereNull('waybill_number')->where('id', (int) $word)))
            ->when($sees, fn (Builder $query) => $query->orWhereIntegerInRaw('supplier_id', Words::named($this->named('suppliers'), $word)))
            ->when($isNamed && ! Phrase::isDate($word), fn (Builder $query) => $query->orWhereIn('id', $this->having('receipt_lines', $word)->select('receipt_id')));
        $found = $this->narrow(Receipt::visibleTo($this->user)->with('supplier'), $words, $orHas, $this->orOfProject('project_id'), $isNamed)->orderByDesc('received_on')->orderByDesc('id')->limit(Search::SHOWN + 1)->get();
        $materials = $this->materials('receipt_lines', 'receipt_id', $found->modelKeys());

        return $found->toBase()->map(fn (Receipt $receipt) => [
            'url' => route('receipts.show', $receipt->id), 'title' => $receipt->title(), 'value' => $receipt->posted_at ? $receipt->received_on->format('d.m.Y') : 'Qaralama',
            'hint' => collect([$this->titles[$receipt->project_id], $sees ? $receipt->supplier?->name : null])->filter()->concat($materials->get($receipt->id, []))->implode(', '),
        ]);
    }

    private function transfers(array $words, bool $isNamed = false): Collection
    {
        $orHas = fn (Builder $query, string $word) => self::orOnDay(self::orNumber($query, $word), $word, 'happened_on')->orWhere(fn (Builder $query) => $this->ofMaterial($query, $word))->orWhereIntegerInRaw('to_site_id', Words::named($this->buildings(), $word))
            ->orWhereIntegerInRaw('site_id', Words::named($this->buildings(), $word))->orWhereIntegerInRaw('user_id', Words::named($this->people(), $word));
        $found = $this->narrow(Transfer::whereIn('project_id', $this->projects->keys())->with(Transfer::PLACES), $words, $orHas, $this->orOfProject('project_id'), $isNamed, self::orNumber(...));

        return $found->orderByDesc('id')->limit(Search::SHOWN + 1)->get()->toBase()->map(fn (Transfer $transfer) => [
            'url' => route('transfers.show', $transfer->id), 'title' => $transfer->title(), 'hint' => "{$this->titles[$transfer->project_id]}, {$transfer->goods()}", 'value' => Transfer::STATUSES[$transfer->status],
        ]);
    }

    /** One question is asked several times until the customer agrees: the last version says how it stands. */
    private function approvals(array $words, bool $isNamed = false): Collection
    {
        $items = fn (string $word) => $this->having('approval_items', $word)->select('approval_id');
        $products = fn (string $word) => DB::table('approval_options')->select('approval_id')->whereRaw(...Words::in("(name || ' ' || coalesce(brand, '') || ' ' || coalesce(model, ''))", $word));
        $orHas = fn (Builder $query, string $word) => self::orNumber($query, $word)->orWhereIn('approvals.id', $items($word))->orWhereIn('approvals.id', $products($word));
        $found = $this->narrow(Approval::visibleTo($this->user)->newest(! $this->user->editsApprovals()), $words, $orHas, $this->orOfProject('project_id'), $isNamed, self::orNumber(...))->orderByDesc('approvals.id')->limit(Search::SHOWN + 1)->get();
        $materials = $this->materials('approval_items', 'approval_id', $found->modelKeys());

        return $found->toBase()->map(fn (Approval $approval) => [
            'url' => route('approvals.show', $approval->id), 'title' => $approval->title(), 'hint' => collect([$this->titles[$approval->project_id]])->concat($materials->get($approval->id, []))->implode(', '), 'value' => Approval::STATUSES[$approval->status],
        ]);
    }

    /** Drawings come with a tender, before there is a project. */
    private function drawings(array $words, bool $isNamed = false): Collection
    {
        $orHas = fn (Builder $query, string $word) => self::orOnDay($query, $word, 'dated_on')->orWhereRaw(...Words::in("(name || ' ' || coalesce(note, ''))", $word));
        $found = $this->narrow(Drawing::where('kind', '!=', Drawing::VISIT)->whereIn('project_id', array_keys($this->withTenders())), $words, $orHas, $this->orOfAny('project_id'), $isNamed);

        return $found->orderByDesc('id')->limit(Search::SHOWN + 1)->get()->toBase()->map(fn (Drawing $drawing) => [
            'url' => route('drawings.show', $drawing->id), 'title' => $drawing->title(), 'hint' => $this->withTenders()[$drawing->project_id].', '.Drawing::KINDS[$drawing->kind], 'value' => $drawing->dated_on?->format('d.m.Y'),
        ]);
    }

    private function visits(array $words, bool $isNamed = false): Collection
    {
        $orHas = fn (Builder $query, string $word) => self::orOnDay($query, $word, 'dated_on')->orWhereRaw(...Words::in("(coalesce(participants, '') || ' ' || coalesce(state, '') || ' ' || coalesce(access_limits, '') || ' ' || coalesce(measurements, ''))", $word));
        $found = $this->narrow(SiteVisit::whereIn('project_id', array_keys($this->withTenders())), $words, $orHas, $this->orOfAny('project_id'), $isNamed);

        return $found->orderByDesc('dated_on')->orderByDesc('id')->limit(Search::SHOWN + 1)->get()->toBase()->map(fn (SiteVisit $visit) => [
            'url' => route('visits.show', $visit->id), 'title' => $visit->title(), 'hint' => collect([$this->withTenders()[$visit->project_id], $visit->participants])->filter()->implode(', '), 'value' => null,
        ]);
    }

    /** A number is meant as a whole: 15 is not 115. */
    private static function orNumber(Builder $query, string $word, string $column = 'number'): Builder
    {
        return preg_match('/^\d{1,9}$/', $word) ? $query->orWhere($column, (int) $word) : $query->orWhereRaw('1 = 0');
    }

    /** "1700" and "1700,50": only for those who see the sums on the pages, and even they do not read them here. */
    private static function orSum(Builder $query, string $word): Builder
    {
        return preg_match('/^\d{1,12}([.,]\d{1,2})?$/', $word) ? $query->orWhere('amount', str_replace(',', '.', $word)) : $query;
    }

    private function orNumberOrSum(Builder $query, string $word): Builder
    {
        return self::orNumber($query, $word, 'id')->when($this->user->seesCash(), fn (Builder $query) => self::orSum($query, $word));
    }

    private static function orOnDay(Builder $query, string $word, string ...$columns): Builder
    {
        return array_reduce(Words::isOfDay($word) ? $columns : [], fn (Builder $query, string $column) => $query->orWhereRaw(...Words::in(Words::day($column), $word)), $query);
    }

    /** Rows about a material that is called so, in the estimate or outside it. */
    private function having(string $table, string $word): Builder
    {
        return DB::table($table)->where(fn (Builder $query) => $this->ofMaterial($query, $word));
    }

    private function ofMaterial(Builder $query, string $word): Builder
    {
        return $query->whereIn('estimate_line_id', $this->linesCalled($word)->where('kind', '!=', 'work'))->orWhereIn('extra_material_id', DB::table('extra_materials')->select('id')->whereRaw(...Words::in('name', $word)));
    }

    private function linesCalled(string $word): Builder
    {
        return DB::table('estimate_lines')->select('id')->whereRaw(...$this->isCalled($word) ? Words::in("(name || ' ' || coalesce(spec, ''))", $word) : ['1 = 0']);
    }

    /** What the lines of the estimates are called, once Names has asked for it. */
    private ?string $called = null;

    /**
     * The different names, marks and sections of the lines: thousands of lines have a few hundred. From now on a word that none of them has is not looked for among the lines.
     *
     * @return Collection<int, object{name: string, spec: ?string, section: string, is_here: int}> also of those that are not in the estimate any more: there are papers about them
     */
    public function lineNames(): Collection
    {
        // The number of a line may have letters too: "14a".
        $names = DB::table('estimate_lines')->whereIn('estimate_id', fn (Builder $query) => $query->select('id')->from('estimates')->whereIntegerInRaw('project_id', $this->projects->keys()))
            ->distinct()->selectRaw("name, spec, section, ltrim(seq, '0123456789') as letters, case when removed_in is null then 1 else 0 end as is_here")->get();
        $this->called = $names->map(fn (object $line) => Text::fold("{$line->name} {$line->spec} {$line->section} {$line->letters}"))->implode("\n");

        return $names;
    }

    /** Whether a line may be called so. Before the names are here, only the database can tell. */
    private function isCalled(string $word): bool
    {
        return $this->called === null || Words::has($this->called, $word);
    }

    /** @return Collection<int, list<string>> the first names in each of the papers, by its id */
    private function materials(string $table, string $column, array $ids, ?callable $only = null): Collection
    {
        return DB::table("{$table} as lines")->leftJoin('estimate_lines', 'estimate_lines.id', '=', 'lines.estimate_line_id')->leftJoin('extra_materials', 'extra_materials.id', '=', 'lines.extra_material_id')
            ->when($only, fn (Builder $query) => $only($query))->whereIntegerInRaw("lines.{$column}", $ids)->orderBy('lines.id')->selectRaw("lines.{$column} as paper, coalesce(estimate_lines.name, extra_materials.name) as name")->get()
            ->groupBy('paper')->map(fn (Collection $lines) => $lines->pluck('name')->unique()->take(3)->values()->all());
    }

    /** @return array<int, string> those who write and answer for things */
    private function people(): array
    {
        return $this->names['people'] ??= User::pluck('full_name', 'id')->all();
    }

    /** @return array<int, string> */
    private function named(string $table): array
    {
        return $this->names[$table] ??= DB::table($table)->pluck('name', 'id')->all();
    }

    /** @var array<int, int> the project of a building */
    private array $siteOf = [];

    /** @var array<int, int> the same of the places that are common to all buildings of a project */
    private array $common = [];

    /** @return array<int, string> "B02 İdman zalı" */
    private function buildings(): array
    {
        if (! isset($this->names['sites'])) {
            $sites = DB::table('sites')->whereIntegerInRaw('project_id', $this->projects->keys())->orderByDesc('project_id')->orderBy('code')->get(['id', 'project_id', 'code', 'name']);
            [$this->names['sites'], $this->siteOf] = [$sites->mapWithKeys(fn (object $site) => [$site->id => "{$site->code} {$site->name}"])->all(), $sites->pluck('project_id', 'id')->all()];
            $this->common = $sites->where('code', Site::GENERAL)->pluck('project_id', 'id')->all();
        }

        return $this->names['sites'];
    }

    /** @return array<int, string> the titles of the projects and of what is still a tender */
    private function withTenders(): array
    {
        return $this->names['tenders'] ??= $this->user->visibleProjects(tenders: true)->get()->mapWithKeys(fn (Project $project) => [$project->id => $project->title()])->all();
    }

    private function orOfAny(string $column): callable
    {
        return fn (Builder $query, string $word) => $query->orWhereIntegerInRaw($column, Words::named($this->withTenders(), $word));
    }
}
