<?php

namespace App\Support;

use App\Models\Estimate;
use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\MaterialRequest;
use App\Models\Project;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\Tender;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What was typed or said in the search field. "borc Metal", "qalıq sement", "smeta Məktəb" and "təchizatçı Metal"
 * name a page; anything else is looked for in all that the person may see. Sums of money never get here:
 * they are on the pages the search leads to, and those check the rights again.
 */
class Search
{
    public const SHOWN = 20;

    /** The words that name a page, the strongest first. */
    private const PAGES = ['borc' => 'debts', 'qali[qg]' => 'balances', 'smeta' => 'estimates', 'techizatci' => 'suppliers'];

    /** What may follow them: people also say "borcu", "qalığından" and "smetaları", but "Borçalı" is a name. */
    private const ENDINGS = '(lar)?([iu]|s[iu]|[iu]?[mn]|[iu]?[mn][iu]z)?(n?[iua]|ya|la|n?[iu]n|n?da(n|k[iu])?)?(d[iu]r)?';

    private const HEADINGS = ['debts' => 'Borc', 'balances' => 'Qalıq', 'estimates' => 'Smetalar', 'suppliers' => 'Təchizatçılar'];

    /** @var list<string> */
    private array $words;

    /** @var list<string> the words without those that name a page */
    private array $rest;

    private ?string $page = null;

    /** @var Collection<int, Project> the person's own, by id: open ones first, then the newest */
    private Collection $projects;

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
    }

    /** @return Collection<int, array{url: string, title: string, hint: string, value: ?string, here?: ItemStock}> what the words name: one page to open, or several to choose from */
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
            'İnvoyslar' => $this->invoices($words),
            'Material sifarişləri' => $this->requests($words),
        ], fn (Collection $rows) => $rows->isNotEmpty());
    }

    /** Every word is there, and at least one of them is about the thing itself, not only about its project. */
    private static function fits(array $words, string $own, string $project = ''): bool
    {
        [$own, $all, $about] = [Text::fold($own), Text::fold("{$own} {$project}"), false];
        foreach ($words as $word) {
            if (! str_contains($all, $word)) {
                return false;
            }
            $about = $about || str_contains($own, $word);
        }

        return $about;
    }

    private function debts(): Collection
    {
        if (! $this->user->seesCash()) {
            return collect();
        }

        return $this->suppliersLike($this->rest, fn (Supplier $supplier) => "{$supplier->name} {$supplier->voen}", '#hesablasma')
            ->concat($this->projects->filter(fn (Project $project) => self::fits($this->rest, $project->title()))->map(fn (Project $project) => $this->projectRow($project, '#maliyye'))->values());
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

    private function estimates(): Collection
    {
        return Estimate::whereIn('project_id', $this->projects->keys())->orderBy('id')->get()->toBase()
            ->filter(fn (Estimate $estimate) => self::fits($this->rest, "{$this->projects[$estimate->project_id]->title()} {$estimate->number}"))
            ->sortBy(fn (Estimate $estimate) => $this->projects->keys()->search($estimate->project_id))->values()
            ->map(fn (Estimate $estimate) => ['url' => route('estimates.show', $estimate->id), 'title' => "Smeta {$estimate->number}", 'hint' => $this->projects[$estimate->project_id]->title(), 'value' => $estimate->dated_on?->format('d.m.Y')]);
    }

    /** First among what has been in the store. Only if there is no such material, among all of them. */
    public function balances(): Collection
    {
        $found = $this->positions($this->rest, moved: true);
        $found = $found->isNotEmpty() ? $found : $this->positions($this->rest, materials: true);
        $stock = $found->groupBy('project_id')->map(fn (Collection $items, int $project) => Supply::stock($project, $items->map->ref()->all()));

        return $found->map(function (EstimateLine|ExtraMaterial $item) use ($stock) {
            $here = $stock[$item->project_id][$item->ref()] ?? new ItemStock;

            return [...$this->positionRow($item), 'url' => route('stock.item', [$item->project_id, $item->ref()]), 'value' => qty($here->onHand())." {$item->unit}", 'isPlan' => false, 'stock' => null, 'here' => $here];
        });
    }

    /**
     * Lines of the estimates and materials outside them. The database leaves out most of the lines, the rest are checked one by one.
     *
     * @param  bool  $materials  without work, which is never stored
     * @param  bool  $moved  only what has been in the store, even if it is not in the estimate any more
     * @return Collection<int, EstimateLine|ExtraMaterial> with project_id
     */
    private function positions(array $words, bool $materials = false, bool $moved = false): Collection
    {
        $inStore = fn (string $column) => StockMovement::whereNotNull($column)->select($column);
        // A code is shown as B01-014 and kept as B01 and 14, so the pattern is tried with zeros and without them.
        $own = "(sites.code || '-00' || seq || ' ' || sites.code || '-0' || seq || ' ' || sites.code || '-' || seq || ' ' || estimate_lines.name || ' ' || coalesce(spec, '') || ' ' || section)";
        $query = DB::table('estimate_lines')->join('estimates', 'estimates.id', '=', 'estimate_lines.estimate_id')->join('sites', 'sites.id', '=', 'estimate_lines.site_id')->join('projects', 'projects.id', '=', 'estimates.project_id')
            ->whereIn('estimates.project_id', $this->projects->keys())
            ->when(! $moved, fn (Builder $query) => $query->whereNull('removed_in'))
            ->when($materials, fn (Builder $query) => $query->where('kind', '!=', 'work'))
            ->when($moved, fn (Builder $query) => $query->whereIn('estimate_lines.id', $inStore('estimate_line_id')))
            ->orderByRaw("case when projects.status = 'closed' then 1 else 0 end")->orderByDesc('projects.id')->orderBy('estimate_lines.estimate_id')->orderBy('estimate_lines.position');
        foreach ($words as $word) {
            $query->whereLike(DB::raw("({$own} || ' ' || projects.code || ' ' || projects.name)"), Text::pattern($word));
        }
        $query->where(function (Builder $query) use ($own, $words) {
            foreach ($words as $word) {
                $query->orWhereLike(DB::raw($own), Text::pattern($word));
            }
        });
        $ids = [];
        foreach ($query->select('estimate_lines.id', 'seq', 'section', 'estimate_lines.name', 'spec', 'sites.code', 'estimates.project_id')->cursor() as $row) {
            if (self::fits($words, EstimateLine::codeOf($row->code, $row->seq)." {$row->name} {$row->spec} {$row->section}", $this->projects[$row->project_id]->title())) {
                $ids[$row->id] = $row->project_id;
            }
            if (count($ids) > self::SHOWN) {
                break;
            }
        }
        $lines = EstimateLine::with(['site', 'estimate'])->findMany(array_keys($ids))->keyBy('id');
        $extras = ExtraMaterial::visibleTo($this->user)->with('site')->whereIn('project_id', $this->projects->keys())->when($moved, fn ($query) => $query->whereIn('id', $inStore('extra_material_id')))->orderByDesc('id')->get()->toBase()
            ->filter(fn (ExtraMaterial $extra) => self::fits($words, "{$extra->code()} {$extra->name}", $this->projects[$extra->project_id]->title()));

        return collect($ids)->map(fn (int $project, int $id) => $lines[$id]->setAttribute('project_id', $project))->values()->concat($extras)->take(self::SHOWN + 1);
    }

    private function projectRow(Project $project, string $place = ''): array
    {
        return ['url' => route('projects.show', $project->id).$place, 'title' => $project->title(), 'hint' => collect([$project->customer->name, $project->address])->filter()->implode(', '), 'value' => Project::STATUSES[$project->status]];
    }

    /** They are no projects yet, so nothing else of them is looked through. */
    private function tenders(array $words): Collection
    {
        return $this->user->visibleProjects(tenders: true)->whereIn('projects.status', array_keys(Project::TENDERS))->with(['customer', 'tender', 'offers', 'estimates'])->orderBy('projects.status', 'desc')->orderByDesc('projects.id')->get()->toBase()
            ->filter(fn (Project $project) => self::fits($words, "{$project->title()} {$project->customer->name} {$project->address} {$project->tender->number}"))->values()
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
        return $this->user->seesMoney() ? InvoiceRows::of($this->user)
            ->filter(fn (array $row) => self::fits($words, "{$row['invoice']->title()} {$row['invoice']->supplier->name} {$row['invoice']->dated_on->format('d.m.Y')}", $row['projects']))->values()
            ->map(fn (array $row) => ['url' => route('invoices.show', $row['invoice']->id), 'title' => $row['invoice']->title(), 'hint' => collect([$row['invoice']->supplier->name, $row['invoice']->dated_on->format('d.m.Y'), $row['projects']])->filter()->implode(', '), 'value' => null]) : collect();
    }

    /** A request has no name of its own: it is known by its number, its author and what it asks for. */
    private function requests(array $words): Collection
    {
        if (! $this->user->seesRequests()) {
            return collect();
        }
        $rows = DB::table('material_request_lines as lines')->leftJoin('estimate_lines', 'estimate_lines.id', '=', 'lines.estimate_line_id')->leftJoin('extra_materials', 'extra_materials.id', '=', 'lines.extra_material_id')
            ->whereIn('lines.request_id', MaterialRequest::visibleTo($this->user)->select('id'))->where('lines.status', '!=', 'cancelled')->orderBy('lines.id')
            ->get(['lines.request_id', 'estimate_lines.name', 'estimate_lines.spec', 'extra_materials.name as extra'])->groupBy('request_id');

        return MaterialRequest::visibleTo($this->user)->with('user')->orderByDesc('id')->get()->toBase()
            ->filter(fn (MaterialRequest $found) => self::fits($words, "{$found->title()} {$found->user->full_name} ".$rows->get($found->id, collect())->map(fn (object $row) => "{$row->name} {$row->spec} {$row->extra}")->implode(' '), $this->projects[$found->project_id]->title()))
            ->map(fn (MaterialRequest $found) => [
                'url' => route('requests.show', $found->id), 'title' => $found->title(), 'value' => MaterialRequest::STATUSES[$found->status],
                'hint' => collect([$this->projects[$found->project_id]->title(), $found->user->full_name, ($found->sent_at ?? $found->created_at)->format('d.m.Y')])->concat($rows->get($found->id, collect())->take(3)->map(fn (object $row) => $row->name ?? $row->extra))->implode(', '),
            ])->values();
    }
}
