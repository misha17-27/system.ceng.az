<?php

namespace App\Support\Summary;

use App\Models\EstimateLine;
use App\Models\ExpenseCategory;
use App\Models\ExtraMaterial;
use App\Models\Project;
use App\Models\Site;
use App\Support\Exact;
use App\Support\Money\Billing;
use App\Support\Money\Coverage;
use App\Support\Money\Debts;
use App\Support\Money\Sums;
use App\Support\Supply\Handed;
use App\Support\Supply\Items;
use App\Support\Supply\Supply;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Every manat of the actual cost, by what it was spent on and with the document that it comes from. Of all time it is ProjectMoney::cost(), to the last qəpik.
 * Only what is in force counts, on its own day: material, masters and machines on the day of the work, even if the report was corrected later.
 */
class Costs
{
    public const KINDS = [
        'material' => 'Material', 'kenar' => 'Smetadan kənar material', 'itki' => 'İtki', 'catdirilma' => 'Çatdırılma və endirim', 'is' => 'İş haqqı', 'montaj' => 'Montaj (invoysla)', 'texnika' => 'Texnika',
    ];

    /** Material, one row for a position. */
    public const POSITIONS = ['material', 'kenar', 'itki'];

    /** What only the invoice of a supplier tells. */
    private const PAPERS = ['catdirilma', 'montaj'];

    /** @var array<string, array<string, object>> see kinds(), by the kind that was asked for */
    private array $kinds = [];

    /** @var array<int, BigDecimal> how much of an accrual stands in the invoice of a supplier already, by its number. Known as soon as documents() is asked for */
    public array $taken = [];

    /** @var array<string, BigDecimal> see elsewhere() */
    private array $elsewhere = [];

    /** @var ?list<object> */
    private ?array $positions = null;

    /** @var ?array<string, string> the names of the categories by their key, see key() */
    private ?array $categories = null;

    /** @var array<string, int> the category that is one row with a kind, by its key */
    private array $merged = [];

    /**
     * @param  list<int>  $projectIds
     * @param  Sums  $sums  of the same projects
     * @param  ?string  $from  the first day, null for the beginning
     * @param  ?string  $until  the last day, null for today and later
     * @param  ?array{lines: list<int>, extras: list<int>}  $items  only these positions, see Items; outside material counts with its line
     * @param  ?Site  $site  only this building
     * @param  ?int  $performer  only this master or owner of a machine
     * @param  ?int  $author  only what this person has written
     * @param  bool  $isLoose  only what belongs to no line of the estimate, see Spent::loose()
     * @param  ?string  $whose  only this part of it, of PlanFact::BELOW
     */
    public function __construct(
        private readonly array $projectIds, private readonly Sums $sums, private readonly ?string $from = null, private readonly ?string $until = null,
        private readonly ?array $items = null, private readonly ?Site $site = null, private readonly ?int $performer = null, private readonly ?int $author = null,
        private readonly bool $isLoose = false, private readonly ?string $whose = null,
    ) {}

    /**
     * @param  string  $only  just this kind. The others may stand there too, and nothing is read for them
     * @return array<string, object{label: string, amount: BigDecimal, isPart: bool}> by the key of the kind, only where there is something. "isPart": the price of some of it is not known
     */
    public function kinds(string $only = ''): array
    {
        if (! isset($this->kinds[$only])) {
            $kinds = [];
            $add = function (string $key, BigDecimal $amount, bool $isPart = false) use (&$kinds): void {
                $one = $kinds[$key] ??= (object) ['label' => $this->names()[$key], 'amount' => Debts::sum([]), 'isPart' => false];
                [$one->amount, $one->isPart] = [$one->amount->plus($amount), $one->isPart || $isPart];
            };
            foreach (in_array($only, ['', ...self::POSITIONS], true) ? $this->positions() : [] as $row) {
                $add($row->kind, $row->amount ?? Debts::sum([]), $row->isPart);
            }
            foreach (in_array($only, ['', ...self::PAPERS], true) ? [...$this->beside(), ...$this->montage()] : [] as $row) {
                $add($row->kind, $row->amount ?? Debts::sum([]), $row->amount === null);
            }
            $hasDocuments = ! in_array($only, [...self::POSITIONS, ...self::PAPERS], true);
            foreach ($hasDocuments ? DB::query()->fromSub($this->documents(), 'documents')->groupBy('kind')->get(['kind', Exact::total('coins', 2, 'amount'), DB::raw('count(*) - count(coins) as unpriced')]) : [] as $row) {
                $add($this->key($row->kind), decimal($row->amount ?? 0)->toScale(2), $row->unpriced > 0);
            }
            foreach ($this->site === null || ! $hasDocuments ? [] : DB::query()->fromSub($this->written(), 'documents')->whereNull('site_id')->groupBy('kind')->get(['kind', Exact::total('coins', 2, 'amount')]) as $row) {
                $this->elsewhere[$this->key($row->kind)] = decimal($row->amount ?? 0)->toScale(2);
            }
            $order = array_flip(array_keys($this->names()));
            uksort($kinds, fn (string $a, string $b) => $order[$a] <=> $order[$b]);
            $this->kinds[$only] = $kinds;
        }

        return $this->kinds[$only];
    }

    public function total(): BigDecimal
    {
        return Debts::sum(array_column($this->kinds(), 'amount'));
    }

    /** What belongs to the choice, but nobody knows to which building. Only when a building is chosen. @param string $kind only of this one */
    public function elsewhere(string $kind = ''): BigDecimal
    {
        $this->kinds($kind);

        return $kind === '' ? Debts::sum($this->elsewhere) : $this->elsewhere[$kind] ?? Debts::sum([]);
    }

    /** Material that was used up or written off: how much of it and what that costs at the average price of today. @return list<object> in no order, see largest() */
    private function positions(): array
    {
        if ($this->positions !== null || $this->performer !== null || ! $this->isAbout('outside')) {
            return $this->positions ??= [];
        }
        $rows = $this->moved(['project_id', 'estimate_line_id', 'extra_material_id', 'kind']);
        $refs = array_values(array_unique(array_map(Supply::ref(...), $rows)));
        // So many that the whole is read faster than each of them.
        $isWhole = $this->from === null && $this->until === null && $this->items === null || count($refs) > 2000;
        $stock = $isWhole ? null : ($refs === [] ? [] : Supply::stocks($this->projectIds, $refs));
        $general = $this->site === null ? [] : $this->byBuilding($rows, fn (object $row) => $stock[$row->project_id][Supply::ref($row)] ?? $this->sums->materials($row->project_id)[Supply::ref($row)]);
        $this->positions = [];
        foreach ($rows as $row) {
            $ref = Supply::ref($row);
            $isOutside = str_starts_with($ref, 'e') && ! isset($this->sums->became($row->project_id)[$ref]);
            if ($this->isLoose && (! $isOutside || isset($this->sums->parents($row->project_id)[$ref]))) {
                continue;
            }
            $kind = $row->kind === 'write_off' ? 'itki' : ($isOutside ? 'kenar' : 'material');
            $item = $stock === null ? $this->sums->materials($row->project_id)[$ref] : $stock[$row->project_id][$ref];
            [$quantity, $amount] = [$until = decimal($row->until), $item->worth($until)];
            if ($this->from !== null) {
                $before = decimal($row->before);
                [$quantity, $amount] = [$until->minus($before), $amount?->minus($item->worth($before))];
            }
            if ($this->site !== null && isset($general["{$row->kind}.{$ref}"])) {
                [$quantity, $amount, $unknown] = $general["{$row->kind}.{$ref}"];
                $this->elsewhere[$kind] = $unknown->plus($this->elsewhere[$kind] ?? 0);
                // It has used nothing since, but its share of what was used before may be rounded another way now. Without that qəpik the buildings of a month are not the whole month.
                if ($quantity->isZero() && ($amount === null || $amount->isZero())) {
                    continue;
                }
            }
            $this->positions[] = (object) [
                'kind' => $kind, 'project_id' => $row->project_id, 'ref' => $ref, 'quantity' => $quantity, 'amount' => $amount, 'isPart' => $amount === null || ! $quantity->isZero() && $item->hasUnpriced(),
            ];
        }

        return $this->positions;
    }

    /**
     * What the used material has cost in every building of a project: general material where it was used up, any other in the building of its own position. All together it is the sum of this kind, of all time.
     *
     * @param  Project  $project  one of these, with its buildings
     * @param  string  $kind  "material" or "kenar"
     * @return list<object{code: ?string, name: string, amount: ?BigDecimal, isPart: bool}> null: not one price is known, and that is not zero
     */
    public function buildings(Project $project, string $kind): array
    {
        [$stock, $sums, $unknown] = [$this->sums->materials($project->id), [], []];
        $refs = array_column(array_filter($this->positions(), fn (object $row) => $row->kind === $kind), 'ref');
        $items = Items::many($project, array_values(array_filter($refs, fn (string $ref) => ! $stock[$ref]->used('company')->isZero())));
        $general = $items->filter(fn (EstimateLine|ExtraMaterial $item) => $item->site->isGeneral())->mapWithKeys(fn (EstimateLine|ExtraMaterial $item) => [$item->ref() => $stock[$item->ref()]])->all();
        $handed = Handed::usedIn($project->id, $general);
        foreach ($items as $item) {
            [$ref, $here] = [$item->ref(), $stock[$item->ref()]];
            foreach (isset($handed[$ref]) ? $handed[$ref]->costs() : [$item->site_id => $here->usedValue()] as $site => $cost) {
                $sums[$site] = $cost === null ? $sums[$site] ?? null : $cost->plus($sums[$site] ?? 0);
                $unknown[$site] = ($unknown[$site] ?? false) || $cost === null || $cost->isPositive() && $here->hasUnpriced();
            }
        }
        $here = array_filter([...$project->sites->all(), null], fn (?Site $site) => array_key_exists($site->id ?? 0, $sums));

        return array_values(array_map(fn (?Site $site) => (object) ['code' => $site?->code, 'name' => $site->name ?? 'Binası bilinmir', 'amount' => $sums[$site->id ?? 0], 'isPart' => $unknown[$site->id ?? 0]], $here));
    }

    /** @return list<object> the positions of one kind, or of all: those without a price first, because somebody has to write it, then the largest sums */
    public function largest(?string $kind = null): array
    {
        $rows = array_values(array_filter($this->positions(), fn (object $row) => $kind === null || $row->kind === $kind));
        // Whole qəpiks, and one comparison each: after five years there are sixty thousand of them.
        $order = array_map(fn (object $row) => $row->amount === null ? PHP_INT_MAX : (int) (string) $row->amount->getUnscaledValue(), $rows);
        array_multisort($order, SORT_DESC, SORT_NUMERIC, array_column($rows, 'project_id'), SORT_ASC, array_map(strval(...), array_column($rows, 'ref')), SORT_ASC, SORT_STRING, $rows);

        return $rows;
    }

    /**
     * How much was used up and written off until the last day, and how much of that before the first one. What was turned back has never happened.
     *
     * @param  list<string>  $of
     * @param  bool  $isShared  only general material, and also of whoever has used none of it since the first day: they share what was used before
     * @return list<object>
     */
    private function moved(array $of, bool $isShared = false): array
    {
        $written = 'coalesce((select daily_reports.user_id from report_materials join daily_reports on daily_reports.id = report_materials.report_id where report_materials.id = stock_movements.report_material_id), stock_movements.user_id)';
        $query = DB::table('stock_movements')->whereIntegerInRaw('stock_movements.project_id', $this->projectIds)->where('stock_movements.owner', 'company')->whereIn('stock_movements.kind', ['use', 'write_off'])->whereNull('stock_movements.reverses_id')
            ->whereNotExists(fn (Builder $back) => $back->from('stock_movements as back')->whereColumn('back.reverses_id', 'stock_movements.id'))
            ->when($this->until !== null, fn (Builder $query) => $query->where('happened_on', '<', day_after($this->until)))
            ->when($this->author !== null, fn (Builder $query) => $query->whereRaw("{$written} = ?", [$this->author]));
        if ($this->items !== null) {
            $query = Supply::only($query, 'stock_movements', [...array_map(strval(...), $this->items['lines']), ...array_map(fn (int $id) => "e{$id}", $this->items['extras'])]);
        }
        if ($this->site !== null) {
            // The positions of this building, and general material: part of it may have been used here.
            $query->leftJoin('estimate_lines', 'estimate_lines.id', '=', 'stock_movements.estimate_line_id')->leftJoin('extra_materials', 'extra_materials.id', '=', 'stock_movements.extra_material_id')
                ->join('sites', 'sites.id', '=', DB::raw('coalesce(estimate_lines.site_id, extra_materials.site_id)'))->where(fn (Builder $here) => $here->where('sites.id', $this->site->id)->orWhere('sites.code', Site::GENERAL));
            $of = [...$of, 'sites.code'];
        }
        $named = array_map(fn (string $column) => str_contains($column, '.') ? $column : "stock_movements.{$column}", $of);
        $before = $this->from === null ? '0' : 'case when happened_on < '.DB::escape($this->from).' then stock_movements.quantity else 0 end';
        $query->groupBy(...$named)->when($isShared, fn (Builder $query) => $query->where('sites.code', Site::GENERAL), fn (Builder $query) => $query->when($this->from !== null, fn (Builder $query) => $query->havingRaw('max(happened_on) >= ?', [$this->from])));

        return $query->get([...$named, Exact::sum($before, 'before'), Exact::sum('stock_movements.quantity', 'until')])->all();
    }

    /**
     * What of the general material was used in the chosen building. Split as Handed::costs() does it, once for all until the last day and once for all before the first one, so that months add up here, too.
     *
     * @param  list<object>  $rows
     * @return array<string, array{BigDecimal, ?BigDecimal, BigDecimal}> by kind and position: quantity, cost, and the cost of what nobody has named a building for
     */
    private function byBuilding(array $rows, callable $stock): array
    {
        $general = array_filter($rows, fn (object $row) => $row->code === Site::GENERAL);
        if ($general === []) {
            return [];
        }
        $here = [];
        foreach ($this->moved(['project_id', 'estimate_line_id', 'extra_material_id', 'kind', 'for_site_id'], isShared: true) as $row) {
            $here["{$row->kind}.".Supply::ref($row)][$row->for_site_id ?? 0] = [decimal($row->before), decimal($row->until)];
        }
        $found = [];
        foreach ($general as $row) {
            [$key, $item, $zero] = ["{$row->kind}.".Supply::ref($row), $stock($row), Debts::sum([])];
            $share = function (int $when, BigDecimal $whole) use ($here, $key, $item): array {
                $used = array_filter(array_column($here[$key] ?? [], $when, null) ? array_map(fn (array $two) => $two[$when], $here[$key]) : [], fn (BigDecimal $quantity) => $quantity->isPositive());
                $worth = $item->worth($whole);

                return $worth === null || $used === [] ? [] : Billing::split($worth, $used);
            };
            [$before, $until] = [$share(0, decimal($row->before)), $share(1, decimal($row->until))];
            $of = fn (int $site) => ($until[$site] ?? $zero)->minus($before[$site] ?? 0);
            $quantity = $here[$key][$this->site->id] ?? [BigDecimal::zero(), BigDecimal::zero()];
            $found[$key] = [$quantity[1]->minus($quantity[0]), $item->worth(BigDecimal::one()) === null ? null : $of($this->site->id), $of(0)];
        }

        return $found;
    }

    /** Delivery less the discount, by invoice and project. What of the discount belongs to goods that went back is gone with them. @return list<object> the newest first */
    public function beside(): array
    {
        if ($this->performer !== null || $this->items !== null || ! $this->isAbout('beside')) {
            return [];
        }
        $lines = fn () => DB::table('invoice_lines')->join('invoices', 'invoices.id', '=', 'invoice_lines.invoice_id')->join('suppliers', 'suppliers.id', '=', 'invoices.supplier_id')
            ->whereIntegerInRaw('invoice_lines.project_id', $this->projectIds)->where('invoices.status', 'posted')->when($this->author !== null, fn (Builder $query) => $query->where('invoices.user_id', $this->author));
        $of = ['invoices.id', 'invoices.number', 'invoices.dated_on', 'invoice_lines.project_id', 'suppliers.name'];
        $rows = $this->within($lines(), 'invoices.dated_on')->where(fn (Builder $some) => $some->where('invoice_lines.delivery', '<>', 0)->orWhere('invoice_lines.discount', '<>', 0))
            ->groupBy(...$of)->orderByDesc('invoices.dated_on')->orderByDesc('invoices.id')->get([...$of, Exact::sum('invoice_lines.delivery', 'delivery'), Exact::sum('invoice_lines.discount', 'discount')]);
        if ($rows->isEmpty()) {
            return [];
        }
        $gone = [];
        $back = Coverage::givenBack($this->projectIds);
        foreach ($back ? $lines()->whereIntegerInRaw('invoice_lines.id', array_keys($back))->where('invoice_lines.discount', '<>', 0)->get(['invoice_lines.*']) : [] as $line) {
            // To the qəpik as SupplierDebt::credit() does it.
            $goods = decimal($line->quantity)->multipliedBy(decimal($line->price))->toScale(2, RoundingMode::HalfUp);
            $share = fn (BigDecimal $of) => $of->multipliedBy($back[$line->id])->dividedBy(decimal($line->quantity), 2, RoundingMode::HalfUp);
            $key = "{$line->invoice_id}.{$line->project_id}";
            $gone[$key] = $share($goods)->minus($share($goods->minus(decimal($line->discount)->toScale(2))))->plus($gone[$key] ?? 0);
        }
        $found = $rows->map(fn (object $row) => (object) [
            'kind' => 'catdirilma', 'type' => 'invoice', 'id' => $row->id, 'project_id' => $row->project_id, 'day' => substr($row->dated_on, 0, 10), 'line' => null, 'who' => $row->name, 'what' => "İnvoys № {$row->number}",
            'amount' => Debts::sum([decimal($row->delivery)])->minus(decimal($row->discount))->plus($gone["{$row->id}.{$row->project_id}"] ?? 0)->toScale(2),
        ])->all();
        if ($this->site !== null) {
            // An invoice is for all buildings.
            $this->elsewhere['catdirilma'] = Debts::sum(array_column($found, 'amount'));

            return [];
        }

        return $found;
    }

    /** Installation in the invoices of suppliers. @return list<object> the newest first; an amount of null: nobody knows how much of the price it is */
    public function montage(): array
    {
        if ($this->performer !== null || ! $this->isAbout('people')) {
            return [];
        }
        $rows = $elsewhere = [];
        foreach (array_reverse($this->sums->work()->montage) as $row) {
            if (! $this->isWithin($row->day) || $this->isLoose && $row->line !== null || $this->author !== null && $row->user_id !== $this->author || $this->items !== null && ! in_array($row->line, $this->items['lines'], true)) {
                continue;
            }
            if ($this->site !== null && $row->site_id === null) {
                $elsewhere[] = $row->amount;
            } elseif ($this->site === null || $row->site_id === $this->site->id) {
                $rows[] = (object) ['kind' => 'montaj', 'type' => 'invoice', 'id' => $row->invoice_id, 'project_id' => $row->project_id, 'day' => $row->day, 'line' => $row->line, 'who' => $row->supplier, 'what' => "İnvoys № {$row->number}", 'amount' => $row->amount];
            }
        }
        $this->elsewhere['montaj'] = Debts::sum(array_filter($elsewhere));

        return $rows;
    }

    /** Whether one of the parts without a line is asked for, or no part at all. */
    private function isAbout(string $whose): bool
    {
        return $this->whose === null || $this->whose === $whose;
    }

    /** What masters, machines and other expenses have cost, document by document, and still in the database: after five years there are fifty thousand of them. "kind" is of KINDS, or the number of the category. */
    public function documents(?string $kind = null): Builder
    {
        return $this->written()->when($this->site !== null, fn (Builder $query) => $query->where('site_id', $this->site->id))->when($kind !== null, fn (Builder $query) => $query->where('kind', isset(self::KINDS[$kind]) ? $kind : substr($kind, 1)));
    }

    private function written(): Builder
    {
        $expenses = $this->within(DB::table('expenses')->join('expense_categories', 'expense_categories.id', '=', 'expenses.category_id')->leftJoin('estimate_lines', 'estimate_lines.id', '=', 'expenses.estimate_line_id')
            ->whereIntegerInRaw('expenses.project_id', $this->projectIds)->whereNull('expenses.cancelled_at'), 'expenses.spent_on')
            ->when($this->items !== null, fn (Builder $query) => $query->whereIntegerInRaw('expenses.estimate_line_id', $this->items['lines']))->when($this->isLoose, fn (Builder $query) => $query->whereNull('expenses.estimate_line_id'))
            ->when($this->author !== null, fn (Builder $query) => $query->where('expenses.user_id', $this->author))->when($this->performer !== null, fn (Builder $query) => $query->whereRaw('1 = 0'))
            // The same parts as Spent::loose() makes.
            ->when($this->whose !== null, fn (Builder $query) => match ($this->whose) {
                'people' => $query->where('covers', 'labour'), 'machines' => $query->whereIn('covers', ExpenseCategory::MACHINES),
                'other' => $query->where(fn (Builder $other) => $other->whereNull('covers')->orWhereNotIn('covers', ExpenseCategory::WORK)), default => $query->whereRaw('1 = 0'),
            })
            ->selectRaw("'expense' as type, expenses.id, expenses.id as opens, expenses.project_id, expenses.spent_on as day, expenses.estimate_line_id as line, estimate_lines.site_id, expenses.payee as who, expense_categories.name as what, ".Exact::coins('expenses.amount')." as coins, {$this->kindOf()} as kind");

        return DB::query()->fromSub($this->accruals()->unionAll($expenses), 'written');
    }

    /** Work that nobody has written a price for stands here as well: its sum is not known, and that is not nothing. */
    private function accruals(): Builder
    {
        $wages = $this->sums->work();
        // What an invoice has already is not counted a second time. It comes off the oldest work, as the invoice was there first. Kept here and not at the terms: they are the same for everybody who asks.
        $counted = $left = [];
        $twice = array_filter($wages->deals, fn (object $deal) => $deal->deducted->isPositive() || $deal->held->isPositive());
        foreach ($twice ? DB::table('accruals')->whereIntegerInRaw('deal_id', array_keys($twice))->where('status', 'confirmed')->whereNotNull('amount')->orderBy('to_on')->orderBy('id')->get(['id', 'deal_id', 'amount']) : [] as $row) {
            $deal = $twice[$row->deal_id];
            $rest = $left[$row->deal_id] ?? ($deal->held->isPositive() ? $deal->accrued : $deal->deducted);
            $off = BigDecimal::min($rest, decimal($row->amount));
            [$left[$row->deal_id], $counted[$row->id]] = [$rest->minus($off), decimal($row->amount)->minus($off)->toScale(2)];
            $off->isPositive() && $this->taken[$row->id] = $off->toScale(2);
        }
        $amount = $counted === [] ? 'accruals.amount' : 'case accruals.id '.implode(' ', array_map(fn (int $id, BigDecimal $sum) => "when {$id} then {$sum}", array_keys($counted), $counted)).' else accruals.amount end';
        $from = fn () => $this->within(DB::table('accruals')->join('deals', 'deals.id', '=', 'accruals.deal_id')->leftJoin('performers', 'performers.id', '=', 'deals.performer_id')->leftJoin('machines', 'machines.id', '=', 'deals.machine_id')
            ->whereIntegerInRaw('accruals.project_id', $this->projectIds)->where('accruals.status', 'confirmed'), 'accruals.to_on')
            ->when($this->performer !== null, fn (Builder $query) => $query->where('deals.performer_id', $this->performer))->when($this->author !== null, fn (Builder $query) => $query->where('accruals.user_id', $this->author))
            ->when($this->whose !== null, fn (Builder $query) => match ($this->whose) {
                'people' => $query->whereNull('deals.machine_id'), 'machines' => $query->whereNotNull('deals.machine_id'), default => $query->whereRaw('1 = 0'),
            });
        $select = fn (Builder $query, string $line, string $site, string $sum) => $query->selectRaw("'accrual' as type, accruals.id, accruals.deal_id as opens, accruals.project_id, accruals.to_on as day, {$line} as line, {$site} as site_id, coalesce(performers.name, machines.kind) as who, "
            // As Machine::title() says it.
            ."case when machines.id is null then deals.title when machines.number is null then machines.kind else machines.kind || ', ' || machines.number end as what, {$sum} as coins, case when deals.machine_id is null then 'is' else 'texnika' end as kind");
        if ($this->items === null && $this->site === null && ! $this->isLoose) {
            return $select($from()->whereRaw("({$amount} <> 0 or accruals.amount is null)"), 'deals.estimate_line_id', 'null', Exact::coins($amount));
        }
        // Part by part: some may be shared out among lines and buildings. The rest is where its line is, and if that is general work, where the report was written or what the terms say.
        $shares = $select($from()->join('accrual_shares', 'accrual_shares.accrual_id', '=', 'accruals.id')->whereNull('accrual_shares.replaced_at')->leftJoin('estimate_lines', 'estimate_lines.id', '=', 'accrual_shares.estimate_line_id'),
            'accrual_shares.estimate_line_id', 'coalesce(estimate_lines.site_id, accrual_shares.site_id)', Exact::coins('accrual_shares.amount'));
        $shared = 'coalesce((select '.Exact::added(Exact::coins('amount')).' from accrual_shares where accrual_id = accruals.id and replaced_at is null), 0)';
        $rest = $select($from()->leftJoin('estimate_lines', 'estimate_lines.id', '=', 'deals.estimate_line_id')->leftJoin('sites', 'sites.id', '=', 'estimate_lines.site_id')->leftJoin('daily_reports', 'daily_reports.id', '=', 'accruals.report_id')->whereRaw('('.Exact::coins($amount)." - {$shared} <> 0 or accruals.amount is null)"),
            'deals.estimate_line_id', "case when sites.code <> '".Site::GENERAL."' then sites.id else coalesce(daily_reports.site_id, deals.site_id, sites.id) end", Exact::coins($amount)." - {$shared}");
        if ($this->isLoose) {
            $shares->whereNull('accrual_shares.estimate_line_id');
            $rest->whereNull('deals.estimate_line_id');
        }
        if ($this->items !== null) {
            $shares->whereIntegerInRaw('accrual_shares.estimate_line_id', $this->items['lines']);
            $rest->whereIntegerInRaw('deals.estimate_line_id', $this->items['lines']);
        }

        return $shares->unionAll($rest);
    }

    /** What people and machines have cost was written as an expense before there were terms. Such a category is one row with them: one name, one sum. */
    private const MERGED = ['is', 'texnika'];

    private function kindOf(): string
    {
        $named = [];
        foreach ($this->categories() as $key => $name) {
            in_array($key, self::MERGED, true) && $named[] = "when {$this->merged[$key]} then '{$key}'";
        }
        $id = DB::connection()->getDriverName() === 'sqlite' ? 'cast(expenses.category_id as text)' : 'cast(expenses.category_id as varchar)';

        return $named ? 'case expenses.category_id '.implode(' ', $named)." else {$id} end" : $id;
    }

    /** @return array<string, string> the names of the categories by the key of their kind. One that is called like another kind says that it is an expense */
    private function categories(): array
    {
        if ($this->categories === null) {
            $this->categories = [];
            foreach (ExpenseCategory::toBase()->orderBy('id')->get(['id', 'name']) as $category) {
                $same = array_search($category->name, self::KINDS, true);
                $isMerged = in_array($same, self::MERGED, true);
                $this->categories[$isMerged ? $same : "k{$category->id}"] = $category->name.($same !== false && ! $isMerged ? ' (əlavə xərc)' : '');
                $isMerged && $this->merged[$same] = $category->id;
            }
        }

        return $this->categories;
    }

    private function key(string $kind): string
    {
        return isset(self::KINDS[$kind]) ? $kind : "k{$kind}";
    }

    /** @return array<string, string> all kinds that there are, whether anything was spent on them or not, by their keys in kinds() */
    public function names(): array
    {
        return self::KINDS + $this->categories();
    }

    /** What a kind is called, as it comes from documents() or stands in kinds(). */
    public function label(string $kind): string
    {
        return $this->names()[$kind] ?? $this->names()[$this->key($kind)];
    }

    private function within(Builder $query, string $day): Builder
    {
        return $query->when($this->from !== null, fn (Builder $query) => $query->where($day, '>=', $this->from))->when($this->until !== null, fn (Builder $query) => $query->where($day, '<', day_after($this->until)));
    }

    private function isWithin(string $day): bool
    {
        return ($this->from === null || $day >= $this->from) && ($this->until === null || $day <= $this->until);
    }
}
