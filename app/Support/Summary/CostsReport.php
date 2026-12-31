<?php

namespace App\Support\Summary;

use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\Project;
use App\Support\Exact;
use App\Support\Money\Debts;
use App\Support\Money\ProjectMoney;
use App\Support\Money\Sums;
use App\Support\Supply\Items;
use Brick\Math\BigDecimal;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** "Bütün xərclər": the kinds with their sums, and behind each of them its positions or its documents. */
class CostsReport implements Report
{
    private readonly Costs $costs;

    private readonly Sums $sums;

    private ?string $kind = null;

    private readonly bool $seesWages;

    /** Instead of one line: all that the estimate does not have any more. */
    public const REMOVED = 'cixarilan';

    /** "movqesiz" is 1 for all that belongs to no line, or one of these words for one row below plan and fact: it opens the same sum. */
    public const LOOSE = ['kenar' => 'outside', 'bolunmeyib' => 'people', 'texnika' => 'machines', 'diger' => 'other', 'catdirilma' => 'beside'];

    /** The one line that was chosen, if there is one. */
    private EstimateLine|ExtraMaterial|null $item = null;

    public function __construct(private readonly Choice $choice)
    {
        $ids = $choice->projectIds();
        $this->sums = new Sums($ids);
        $this->costs = new Costs($ids, $this->sums, $choice->from, $choice->until, $this->items(), $choice->site, $choice->performer()?->id, $choice->person('yazan')?->id, $choice->has('movqesiz'), self::LOOSE[$choice->word('movqesiz')] ?? null);
        $this->seesWages = $choice->user->seesWages();
    }

    public static function keys(): array
    {
        return ['dovr', 'layihe', 'bina', 'nov', 'q', 'movqesiz', 'usta', 'yazan'];
    }

    public function words(): array
    {
        return [...$this->choice->words(self::keys()), ...$this->kind() === '' ? [] : ["Növ: {$this->costs->label($this->kind())}"], ...$this->item ? ["Mövqe: {$this->item->code()} {$this->item->name}"] : [], ...$this->isRemoved() ? ['Yalnız smetadan çıxarılmış mövqelər'] : []];
    }

    public function costs(): Costs
    {
        return $this->costs;
    }

    /** Who has earned how much is not for everybody who sees the cost: they get one sum. @return array<string, string> the kinds that can be opened, by their word in the address */
    public function names(): array
    {
        return array_diff_key($this->costs->names(), $this->seesWages ? [] : ['is' => 1, 'texnika' => 1]);
    }

    /** The chosen kind, or an empty text. */
    public function kind(): string
    {
        return $this->kind ??= isset($this->names()[$kind = $this->choice->word('nov')]) ? $kind : '';
    }

    /** Whether one kind, some lines or what belongs to none was opened: there must be a way back. */
    public function isPart(): bool
    {
        return $this->kind() !== '' || $this->item !== null || $this->isRemoved() || $this->choice->has('movqesiz');
    }

    private function isRemoved(): bool
    {
        return $this->choice->project && $this->choice->word('movqe') === self::REMOVED;
    }

    /** Everything of all time is the actual cost, as it stands on the panel. @param bool $ofKind if one kind was opened, all of that */
    private function isWhole(bool $ofKind = false): bool
    {
        return ($ofKind ? ! $this->choice->has('movqesiz') : ! $this->isPart()) && $this->choice->from === null && $this->choice->until === null && ! array_filter(['bina', 'q', 'usta', 'yazan'], $this->choice->has(...));
    }

    /** What the opened material has cost in every building, if nothing else was chosen: all of it together is the sum on top. One building has all of it. @return list<object> see Costs::buildings() */
    public function buildings(): array
    {
        [$choice, $isAll] = [$this->choice, $this->item === null && ! $this->isRemoved() && $this->isWhole(ofKind: true)];

        return $isAll && $choice->project !== null && in_array($this->kind(), ['material', 'kenar'], true) && $choice->project->onlySite() === null ? $this->costs->buildings($choice->project, $this->kind()) : [];
    }

    /** That may lack more than prices: a month that nobody has confirmed, work that nobody was paid for yet. */
    private function lacks(): bool
    {
        return $this->choice->projects->only($this->choice->projectIds())->contains(fn (Project $project) => (new ProjectMoney($project, $this->sums))->isPart());
    }

    /**
     * Why something is missing. Of one project all of it, and of several which ones: each of them says it on its own page.
     *
     * @param  array<string, object>  $shown  the kinds that stand here
     * @return list<object> see ProjectMoney::reasons()
     */
    private function reasons(array $shown): array
    {
        $why = fn (string $text, array $names = [], int $more = 0, string $all = '') => (object) ['text' => $text, 'names' => $names, 'more' => max(0, $more), 'all' => $all, 'then' => '', 'do' => null];
        if ($this->isWhole()) {
            $part = $this->choice->projects->only($this->choice->projectIds())->map(fn (Project $project) => new ProjectMoney($project, $this->sums))->filter->isPart();

            return $this->choice->project ? $part->flatMap(fn (ProjectMoney $money) => $money->reasons($this->choice->user))->values()->all()
                : [$why('Bu layihələrdə hər şey məlum deyil', $part->take(5)->map(fn (ProjectMoney $money, int $id) => [$this->code($id), route('summary.costs', $this->choice->with(['layihe' => $id]))])->values()->all(), $part->count() - 5, route('summary.costs', $this->choice->with()))];
        }
        $unknown = array_values(array_filter(array_intersect_key($shown, array_flip(Costs::POSITIONS)) ? $this->costs->largest($this->kind() ?: null) : [], fn (object $row) => $row->isPart));
        [$lines, $extras] = $this->named($some = array_slice($unknown, 0, 5));
        $names = array_map(function (object $row) use ($lines, $extras) {
            $item = str_starts_with($row->ref, 'e') ? $extras[(int) substr($row->ref, 1)] : $lines[(int) $row->ref];

            return ["{$item->name} ({$item->code()})", $this->choice->user->seesStock() ? route('stock.item', [$row->project_id, $row->ref]) : route('projects.show', $row->project_id)];
        }, $some);
        $rest = array_filter(array_diff_key($shown, array_flip(Costs::POSITIONS)), fn (object $kind) => $kind->isPart);

        return [...$unknown ? [$why('Alış qiyməti məlum deyil', $names, count($unknown) - 5, route('summary.costs', $this->choice->with()))] : [], ...$rest ? [$why('Bəzi məbləğlər hələ yazılmayıb', array_map(fn (string $key) => [$rest[$key]->label, isset($this->names()[$key]) && $key !== $this->kind() ? route('summary.costs', $this->choice->with(['nov' => $key])) : ''], array_keys($rest)))] : []];
    }

    /** What may stand here two times, among the installation in invoices and among what masters have earned, until somebody has answered. Of the whole cost, and only for whoever may know what they earn. @return list<string> */
    private function twice(): array
    {
        $ids = $this->seesWages && $this->isWhole() ? $this->choice->projectIds() : [];
        $found = array_filter(array_map(fn (int $id) => $this->sums->wages()->of($id)->twice, array_combine($ids, $ids)), fn (BigDecimal $sum) => $sum->isPositive());
        // Only the manager and the director are asked whether it is the same work, and in a closed project nobody is.
        $isAsked = $this->choice->user->approvesReports() && $this->choice->projects->only(array_keys($found))->contains(fn (Project $project) => ! $project->isClosed());

        return $found ? ['Təkrar ola bilər: '.azn(Debts::sum($found)).' AZN. Təchizatçının invoysundakı montaj ilə ustanın gördüyü iş eyni ola bilər.'.($isAsked ? ' Layihənin “Ustalar və texnika” səhifəsində “Eyni işdir?” sualına cavab verin.' : '')] : [];
    }

    /** @return ?string where the question is answered, if this person is asked about the one project that was chosen */
    public function asks(): ?string
    {
        $project = $this->choice->project;

        return $project && ! $project->isClosed() && $this->choice->user->approvesReports() && $this->twice() !== [] ? route('deals', $project->id).'#ne-etmeli' : null;
    }

    /** One line with all that belongs to it, or whatever has these words. @return ?array{lines: list<int>, extras: list<int>} null for everything */
    private function items(): ?array
    {
        [$project, $ref, $text] = [$this->choice->project, $this->choice->word('movqe'), $this->choice->word('q')];
        // Outside material that has become a line, or is a detail of it, counts with it.
        $with = function (array $lines, array $extras = []): array {
            $own = array_flip($lines);
            foreach ($this->choice->projectIds() as $id) {
                foreach ($this->sums->became($id) + $this->sums->parents($id) as $extra => $line) {
                    isset($own[$line]) && $extras[] = (int) substr($extra, 1);
                }
            }

            return ['lines' => $lines, 'extras' => array_values(array_unique($extras))];
        };
        if ($this->isRemoved()) {
            return $with(DB::table('estimate_lines')->whereIn('estimate_id', DB::table('estimates')->where('project_id', $project->id)->select('id'))->whereNotNull('removed_in')->orderBy('id')->pluck('id')->map(intval(...))->all());
        }
        if ($project && preg_match('/^'.Items::REF.'$/', $ref)) {
            $this->item = $item = Items::find($project, $ref, $this->choice->user, withWorks: true);

            return $item instanceof ExtraMaterial ? ['lines' => [], 'extras' => [$item->id]] : $with([$item->id]);
        }

        return $text === '' ? null : $with(...Items::called($this->choice->projectIds(), $text, $this->choice->user));
    }

    public function hasDays(): bool
    {
        return true;
    }

    public function nothing(): string
    {
        return 'Seçdiyiniz dövrdə heç nə yoxdur. Başqa dövr və ya layihə seçin.';
    }

    public function table(bool $isWhole = false, bool $isExcel = false): Table
    {
        // The mark beside the whole cost asks for all that is known about the pay, see lacks(). So it is read once, and not first without the debts.
        $this->isWhole() && $this->sums->wages();
        $shown = $this->kind() === '' ? $this->costs->kinds() : array_intersect_key($this->costs->kinds($this->kind()), [$this->kind() => 1]);
        $elsewhere = $this->costs->elsewhere($this->kind());
        $remarks = [...array_intersect_key($shown, array_flip(Costs::POSITIONS)) ? ['Material bu günkü orta alış qiyməti ilə hesablanır. Yeni invoys gələndə keçmiş ayların məbləği dəyişə bilər.'] : [], ...$elsewhere->isZero() ? [] : ['Binası bilinməyən xərclər bura daxil deyil: '.azn($elsewhere).' AZN.'], ...$this->twice()];
        // The whole cost lacks something exactly where it does on the panel: a package that nobody has divided is still counted, all of it as goods.
        $isPart = $this->isWhole() ? $this->lacks() : in_array(true, array_column($shown, 'isPart'), true);
        $partial = $isPart ? ['Cəmi, AZN'] : [];
        $reasons = $isPart ? $this->reasons($shown) : [];
        $total = Table::row(['name' => 'Cəmi', 'amount' => $sum = Debts::sum(array_column($shown, 'amount'))], hints: ['amount' => $isPart ? 'natamam' : ''], isSum: true);
        if ($this->kind() === '' && ! $isWhole) {
            $rows = [];
            foreach ($this->costs->kinds($this->kind()) as $key => $kind) {
                $opens = $this->seesWages || ! in_array($key, ['is', 'texnika'], true);
                $rows[] = Table::row(['name' => $kind->label, 'amount' => $kind->amount], $opens ? ['name' => route('summary.costs', $this->choice->with(['nov' => $key])), 'amount' => route('summary.costs', $this->choice->with(['nov' => $key]))] : [], ['amount' => $kind->isPart ? 'natamam' : '']);
            }

            return new Table(['name' => ['Növ', Table::TEXT, 40], 'amount' => ['Məbləğ, AZN', Table::MONEY, 18]], count($rows), fn (int $from, ?int $many) => array_slice($rows, $from, $many), $total, $remarks, ['Cəmi, AZN' => $sum], $partial, isNoted: true, reasons: $reasons);
        }
        $several = $this->choice->project === null;
        $positions = in_array($this->kind(), Costs::POSITIONS, true);
        $columns = [
            ...$this->kind() === '' ? ['kind' => ['Növ', Table::TEXT, 24]] : [], ...$several ? ['project' => ['Layihə', Table::TEXT, 10]] : [], ...$positions ? [] : ['day' => ['Gün', Table::DAY, 12]],
            'name' => [$positions ? 'Material' : 'Nəyə', Table::TEXT, 46], ...$positions ? [] : ['who' => ['Kimə', Table::TEXT, 28], 'line' => ['Mövqe', Table::TEXT, 34]],
            ...$positions || $this->kind() === '' ? ['quantity' => ['Miqdar', Table::QUANTITY, 14], 'unit' => ['Vahid', Table::TEXT, 9]] : [], 'amount' => ['Məbləğ, AZN', Table::MONEY, 18],
        ];
        // The first column of the page is what a row is called by.
        $columns = $isExcel ? $columns : ['name' => $columns['name'], ...array_diff_key($columns, ['name' => 1])];
        [$counts, $parts] = [[], $this->parts($positions || $this->kind() === '')];
        foreach ($parts as $key => [$count]) {
            $counts[$key] = $count;
        }

        return new Table($columns, array_sum($counts), function (int $from, ?int $many) use ($parts, $counts): iterable {
            foreach ($parts as $key => [, $rows]) {
                if ($many !== 0 && $from < $counts[$key]) {
                    $some = $many === null ? null : min($many, $counts[$key] - $from);
                    yield from $rows($from, $some);
                    $many = $many === null ? null : $many - $some;
                }
                $from = max(0, $from - $counts[$key]);
            }
        }, $total, $remarks, ['Cəmi, AZN' => $sum], $partial, isNoted: true, reasons: $reasons);
    }

    /** What stands one below the other: positions, then invoices, then what the database brings page by page. @return array<string, array{int, callable(int, ?int): iterable<object>}> how many rows, and some of them */
    private function parts(bool $hasUnits): array
    {
        $parts = [];
        $is = fn (string $kind) => $this->kind() === '' || $this->kind() === $kind;
        foreach (Costs::POSITIONS as $kind) {
            if ($is($kind) && isset($this->costs->kinds($this->kind())[$kind])) {
                $rows = $this->costs->largest($kind);
                $parts[$kind] = [count($rows), fn (int $from, ?int $many) => $this->positions(array_slice($rows, $from, $many), $hasUnits)];
            }
        }
        foreach (['catdirilma' => $this->costs->beside(...), 'montaj' => $this->costs->montage(...)] as $kind => $read) {
            if ($is($kind) && isset($this->costs->kinds($this->kind())[$kind])) {
                $rows = $read();
                $parts[$kind] = [count($rows), fn (int $from, ?int $many) => $this->papers(array_slice($rows, $from, $many))];
            }
        }
        $rest = array_diff_key($this->costs->kinds($this->kind()), array_flip([...Costs::POSITIONS, 'catdirilma', 'montaj']));
        if (! $this->seesWages) {
            foreach (array_intersect_key($rest, ['is' => 1, 'texnika' => 1]) as $key => $kind) {
                $parts[$key] = [1, fn () => [Table::row(['kind' => $kind->label, 'name' => $kind->label, 'amount' => $kind->amount], hints: ['amount' => $kind->isPart ? 'natamam' : ''])]];
            }
            $rest = array_diff_key($rest, ['is' => 1, 'texnika' => 1]);
        }
        if ($this->kind() === '' ? $rest !== [] : isset($rest[$this->kind()])) {
            $query = fn (): Builder => $this->costs->documents($this->kind() ?: null)->when($this->kind() === '' && ! $this->seesWages, fn (Builder $query) => $query->whereNotIn('kind', ['is', 'texnika']));
            $parts['documents'] = [$query()->count(), fn (int $from, ?int $many) => $this->documents($query(), $from, $many)];
        }

        return $parts;
    }

    /**
     * @param  list<object>  $rows  of Costs::largest()
     * @param  bool  $hasUnits  whether the unit has a column of its own
     */
    private function positions(array $rows, bool $hasUnits): iterable
    {
        // The names of so many at a time, however many there are.
        foreach (array_chunk($rows, 1000) as $some) {
            [$lines, $extras] = $this->named($some);
            foreach ($some as $row) {
                $item = str_starts_with($row->ref, 'e') ? $extras[(int) substr($row->ref, 1)] : $lines[(int) $row->ref];
                yield Table::row(['kind' => Costs::KINDS[$row->kind], 'project' => $this->code($row->project_id), 'code' => $item->code(), 'name' => $item->name, 'quantity' => $row->quantity, 'unit' => $item->unit, 'amount' => $row->amount],
                    $this->choice->user->seesStock() ? ['name' => route('stock.item', [$row->project_id, $row->ref])] : [], ['name' => $hasUnits ? '' : $item->unit, 'amount' => $row->quantity->isZero() ? 'yuvarlaqlaşdırma' : ($row->isPart && $row->amount !== null ? 'natamam' : '')]);
            }
        }
    }

    /** @param list<object{ref?: string, line?: ?int}> $rows @return array{array<int, EstimateLine>, array<int, ExtraMaterial>} */
    private function named(array $rows): array
    {
        $refs = array_map(fn (object $row) => (string) ($row->ref ?? $row->line), $rows);
        $sites = $this->choice->projects->flatMap(fn (Project $project) => $project->sites)->keyBy('id');
        $lines = $extras = [];
        foreach (EstimateLine::whereIntegerInRaw('id', array_filter($refs, fn (string $ref) => $ref !== '' && $ref[0] !== 'e'))->get() as $line) {
            $lines[$line->id] = $line->setRelation('site', $sites[$line->site_id]);
        }
        $ids = array_map(fn (string $ref) => (int) substr($ref, 1), array_filter($refs, fn (string $ref) => $ref !== '' && $ref[0] === 'e'));
        foreach ($ids ? ExtraMaterial::whereIntegerInRaw('id', $ids)->get() : [] as $extra) {
            $extras[$extra->id] = $extra->setRelation('site', $sites[$extra->site_id]);
        }

        return [$lines, $extras];
    }

    private function code(int $projectId): string
    {
        return $this->choice->projects[$projectId]->code;
    }

    /** @param iterable<object> $rows with kind, type, opens, project_id, day, line, who, what and amount */
    private function papers(iterable $rows): iterable
    {
        foreach (collect($rows)->chunk(1000) as $some) {
            [$lines] = $this->named($some->all());
            foreach ($some as $row) {
                $line = $lines[$row->line ?? 0] ?? null;
                $url = match ($row->type) {
                    'invoice' => $this->choice->user->seesMoney() ? route('invoices.show', $row->id) : null, 'expense' => $this->choice->user->seesMoney() ? route('expenses.show', $row->id) : null, 'accrual' => $this->seesWages ? route('deals.show', $row->opens) : null,
                };
                yield Table::row(['kind' => $this->costs->label($row->kind), 'project' => $this->code($row->project_id), 'day' => $row->day, 'name' => $row->what ?? "Hesablama № {$row->id}", 'who' => $row->who ?? '', 'line' => $line ? "{$line->code()} {$line->name}" : '', 'amount' => $row->amount],
                    $url ? ['name' => $url] : [], ['amount' => $row->type === 'accrual' && isset($this->costs->taken[$row->id]) ? 'invoysdadır: '.azn($this->costs->taken[$row->id]) : '']);
            }
        }
    }

    private function documents(Builder $query, int $from, ?int $many): iterable
    {
        // One accrual may be several rows here, shared out among lines: without an order of its own a page could have one of them twice and leave out another.
        $rows = $query->orderByDesc('day')->orderByDesc('type')->orderByDesc('id')->orderBy('line')->orderBy('site_id')->orderBy('coins')->when($many !== null, fn (Builder $query) => $query->offset($from)->limit($many))->select('*')->addSelect(Exact::shown('coins', 2, 'amount'))->get();

        return $this->papers($rows->each(fn (object $row) => $row->amount = $row->coins === null ? null : decimal($row->amount)->toScale(2)));
    }
}
