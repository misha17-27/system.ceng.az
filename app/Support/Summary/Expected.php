<?php

namespace App\Support\Summary;

use App\Models\ExpenseCategory;
use App\Models\Project;
use App\Support\Exact;
use App\Support\Money\Debts;
use App\Support\Money\ProjectMoney;
use App\Support\Money\Sums;
use App\Support\Supply\Supply;
use Brick\Math\BigDecimal;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What a project will bring in the end: the contract as it is now, less what has been spent, less what is still to be spent. Every manat is in it once.
 * One statement counts line by line what is still to be spent, for all projects of a page at once. The page of one project shows the lines out of the same statement.
 */
class Expected
{
    /** What is counted line by line. A line never has less than nothing in any of them: what one has cost too much is not hidden behind another. */
    public const PARTS = ['purchase', 'work', 'owing'];

    /** @var ?array<int, object> what the lines of a project add up to */
    private ?array $found = null;

    /** @var array<int, array<int, BigDecimal>> what the lines without a price are sold for, by project and line */
    private array $unpriced = [];

    /** @param list<int> $projectIds */
    public function __construct(private readonly array $projectIds, private readonly Sums $sums) {}

    /**
     * @return ?object{contract: BigDecimal, isSigned: bool, cost: BigDecimal, hand: BigDecimal, purchase: BigDecimal, work: BigDecimal, owing: BigDecimal, loose: BigDecimal, out: BigDecimal, unknown: int, unknownSale: BigDecimal, isPart: bool, result: BigDecimal}
     *     null: not one line has a price, and nothing can be expected of it; loose: what was taken off "owing", so its lines less this are that part
     */
    public function of(Project $project, ?ProjectMoney $money = null): ?object
    {
        $this->found ??= $this->read();
        $row = $this->found[$project->id] ?? null;
        if ($row === null || ! $row->priced) {
            return null;
        }
        $money ??= new ProjectMoney($project, $this->sums);
        // Those who are paid without saying for which line have done some of the work that no line has been charged for yet.
        $loose = BigDecimal::min((new Spent($project->id, $this->sums))->loose()->people, $row->owing);
        $found = (object) [
            'isSigned' => ($signed = $this->sums->settled($project->id)->now) !== null, 'contract' => $signed ?? $row->sale, 'cost' => $money->cost() ?? Debts::sum([]), 'hand' => $money->stockValue() ?? Debts::sum([]),
            'purchase' => $row->purchase, 'work' => $row->work, 'owing' => $row->owing->minus($loose)->toScale(2), 'loose' => $loose, 'out' => $this->out($project->id),
            'unknown' => count($unpriced = $this->unpriced[$project->id] ?? []), 'unknownSale' => Debts::sum($unpriced), 
            // Work that nobody has been charged for is "owing". In a closed project there is no such part any more, so there it is missing.
            'isPart' => $unpriced !== [] || $money->usedUnknown() + $money->stockUnknown() > 0 || $project->isClosed() && $money->isPart(),
        ];
        $found->result = array_reduce(['cost', 'hand', 'purchase', 'work', 'owing', 'out'], fn (BigDecimal $rest, string $part) => $rest->minus($found->{$part}), $found->contract);

        return $found;
    }

    /**
     * The lines that one of the parts is made of, the largest first. All together they are that part; only of "owing" the pay without a line is still taken off, see of().
     *
     * @param  string  $part  of PARTS, or "unknown" for the lines that nobody has written a price for
     */
    public function linesOf(string $part): Builder
    {
        return DB::query()->fromSub($this->lines(), 'lines')->when($part === 'unknown', fn (Builder $query) => $query->where('is_unknown', 1)->orderByDesc('sale'), fn (Builder $query) => $query->where($part, '>', 0)->orderByDesc($part))->orderBy('id')
            ->select('id')->addSelect(Exact::shown('lack', 4, 'lack'), Exact::shown('todo', 4, 'todo'), Exact::shown('done', 4, 'done'), Exact::shown($part === 'unknown' ? 'sale' : $part, 2, 'amount'));
    }

    /** Until its price is written, a line is expected to cost what it is sold for. What it has cost already is in the cost; a loss that can be seen is not hidden. */
    private function out(int $projectId): BigDecimal
    {
        $lines = $this->unpriced[$projectId] ?? [];
        $has = $lines ? (new Spent($projectId, $this->sums))->ofLines(array_keys($lines), withHand: true) : [];

        return Debts::sum(array_map(fn (int $line, BigDecimal $sale) => BigDecimal::max($sale->minus($has[$line] ?? 0), 0), array_keys($lines), $lines));
    }

    private function read(): array
    {
        [$found, $zero] = [[], Debts::sum([])];
        // Those that still need a price stay apart, one by one: what they have cost already is known here and not in the database.
        $alone = 'case when is_unknown = 1 then id end';
        $rows = DB::query()->fromSub($this->lines(), 'lines')->groupByRaw("project_id, {$alone}")
            ->get(['project_id', DB::raw("{$alone} as line"), DB::raw('sum(is_priced) as priced'), Exact::total('sale', 2, 'sale'), ...array_map(fn (string $part) => Exact::total($part, 2, $part), self::PARTS)]);
        foreach ($rows as $row) {
            $all = $found[$row->project_id] ??= (object) ['priced' => 0, 'sale' => $zero, 'purchase' => $zero, 'work' => $zero, 'owing' => $zero];
            $all->priced += (int) $row->priced;
            $all->sale = $all->sale->plus($sale = decimal($row->sale)->toScale(2));
            if ($row->line !== null) {
                $this->unpriced[$row->project_id][$row->line] = $sale;
            } else {
                foreach (self::PARTS as $part) {
                    $all->{$part} = decimal($row->{$part})->toScale(2);
                }
            }
        }

        return $found;
    }

    /**
     * Every line of the estimates with what is still expected of it, in the units of Exact.
     * need: not done yet; lack: has to be bought; todo: nobody has been charged for it yet; is_unknown: it still needs a price that nobody has written.
     */
    public function lines(): Builder
    {
        $of = fn (string $sum) => "sum({$sum}) over (partition by root)";
        // One line that goes on at another price (step 21) is one line here: what lies there under one of them is there for the other, too. What is lacking is lacking of the last one first.
        $covered = "case when {$of('is_reported')} > 0 then ".Exact::most("{$of('hand')} - ".Exact::most("{$of('done')} - {$of('used')}"))." else {$of('hand')} + {$of('used')} end";
        $later = 'sum(need) over (partition by root order by id desc rows between unbounded preceding and current row) - need';
        $lack = Exact::least('need', Exact::most(Exact::most("{$of('need')} - {$covered}")." - ({$later})"));
        $open = DB::query()->fromSub($this->facts(), 'facts')->select('facts.*')
            // Handed over: nothing is bought or built any more.
            ->selectRaw("case when is_going = 1 then {$lack} else 0 end as lack")->selectRaw('case when is_going = 1 then '.Exact::most('volume - '.Exact::most('done', 'ahead')).' else 0 end as todo');
        $priced = DB::query()->fromSub($open, 'open')->select('open.*')
            ->selectRaw('case when lack > 0 and buy is null or (todo > 0 or done > 0 and is_closed = 0) and pay is null then 1 else 0 end as is_unknown');
        [$buys, $builds, $rest] = [Exact::times('lack', 'coalesce(buy, 0)'), Exact::times('todo', 'coalesce(pay, 0)'), "case when is_moved = 1 then labour - early else spent - early end"];
        $purchase = "case when is_reported = 1 or is_moved = 1 then {$buys} else ".Exact::most("{$buys} - ".Exact::most("{$rest} - {$builds}")).' end';
        $work = "case when is_reported = 1 then {$builds} else ".Exact::most("{$builds} - ({$rest})").' end';
        $owing = 'case when is_reported = 1 and is_closed = 0 then '.Exact::most(Exact::times('done', 'coalesce(pay, 0)').' - labour').' else 0 end';

        return DB::query()->fromSub($priced, 'priced')->select('priced.id', 'priced.project_id', 'priced.lack', 'priced.todo', 'priced.done', 'priced.hand', 'priced.buy', 'priced.pay', 'priced.labour', 'priced.spent', 'priced.is_unknown', 'priced.is_priced')
            ->selectRaw(Exact::times('volume', 'coalesce(sale_price, 0)').' as sale')
            ->selectRaw("case when is_unknown = 1 then 0 else {$purchase} end as purchase")->selectRaw("case when is_unknown = 1 then 0 else {$work} end as work")->selectRaw("case when is_unknown = 1 then 0 else {$owing} end as owing");
    }

    /** What is known of every line, whoever has written it. */
    private function facts(): Builder
    {
        $price = fn (string $column, string $else = '') => "case when estimate_lines.{$column} is not null then ".Exact::units("estimate_lines.{$column}")." {$else} end";
        $volume = Exact::units('case when estimate_lines.removed_in is null then estimate_lines.quantity else 0 end');
        // Put together before they are joined. SQLite takes the list of written() alone for a short one and would go through all of it for every line of the estimates.
        $sum = fn (string $what) => Exact::added($what)." as {$what}";
        $known = DB::query()->fromSub($this->reported()->unionAll($this->goods())->unionAll($this->written()), 'some')->groupBy('line_id')
            ->selectRaw("line_id, max(is_reported) as is_reported, max(is_moved) as is_moved, {$sum('done')}, {$sum('hand')}, {$sum('used')}, max(root) as root, {$sum('labour')}, {$sum('spent')}, {$sum('ahead')}, {$sum('early')}");
        $of = fn (string $what) => "coalesce(known.{$what}, 0) as {$what}";

        return DB::table('estimates')->join('projects', 'projects.id', '=', 'estimates.project_id')->join('estimate_lines', 'estimate_lines.estimate_id', '=', 'estimates.id')->leftJoinSub($known, 'known', 'known.line_id', '=', 'estimate_lines.id')
            ->whereIntegerInRaw('estimates.project_id', $this->projectIds)
            ->select('estimate_lines.id', 'estimates.project_id')->selectRaw("{$volume} as volume")->selectRaw($price('purchase_price', "when estimate_lines.kind = 'work' then 0").' as buy')->selectRaw($price('labor_price').' as pay')->selectRaw($price('sale_price').' as sale_price')
            ->selectRaw('case when estimate_lines.removed_in is null and (estimate_lines.purchase_price is not null or estimate_lines.labor_price is not null) then 1 else 0 end as is_priced')
            ->selectRaw("case when projects.status in ('handed', 'closed') then 0 else 1 end as is_going, case when projects.status = 'closed' then 1 else 0 end as is_closed")
            ->selectRaw(implode(', ', array_map($of, ['is_reported', 'is_moved', 'done', 'hand', 'used', 'labour', 'spent', 'early'])))
            ->selectRaw('coalesce(known.root, estimate_lines.id) as root, '.Exact::most("{$volume} - coalesce(known.done, 0)").' as need, '.Exact::least('coalesce(known.ahead, 0)', $volume).' as ahead');
    }

    /** What is done by the reports in force. */
    private function reported(): Builder
    {
        return DB::table('report_works')->join('daily_reports', 'daily_reports.id', '=', 'report_works.report_id')->whereIntegerInRaw('project_id', $this->projectIds)->where('daily_reports.status', 'approved')
            ->whereNotExists(fn (Builder $newer) => $newer->from('daily_reports as newer')->whereColumn('newer.corrects_id', 'daily_reports.id')->where('newer.status', 'approved'))
            ->groupBy('estimate_line_id')->selectRaw('estimate_line_id as line_id, 1 as is_reported, 0 as is_moved, '.Exact::added(Exact::units('quantity + extra_quantity')).' as done, 0 as hand, 0 as used, cast(null as bigint) as root, 0 as labour, 0 as spent, 0 as ahead, 0 as early');
    }

    /** What lies there and what was used up, whoever has paid for it. Outside material that has become a line since belongs to that line. */
    private function goods(): Builder
    {
        $of = fn (string $line) => "{$line} as line_id, 0 as is_reported, 1 as is_moved, 0 as done, ".Exact::added(Exact::units(Supply::HAND)).' as hand, '.Exact::added(Exact::units(Supply::USED)).' as used, cast(null as bigint) as root, 0 as labour, 0 as spent, 0 as ahead, 0 as early';

        // Two questions: a join with coalesce() would go past the index. The project chooses the index and not "has a line", which nearly every movement has.
        return DB::table('stock_movements')->whereIntegerInRaw('project_id', $this->projectIds)->whereNotNull(aside('estimate_line_id'))->groupBy(aside('estimate_line_id'))->selectRaw($of('+estimate_line_id'))
            ->unionAll(DB::table('extra_materials')->join('stock_movements', 'stock_movements.extra_material_id', '=', 'extra_materials.id')->whereIntegerInRaw('extra_materials.project_id', $this->projectIds)->whereNotNull('line_id')->groupBy('line_id')->selectRaw($of('line_id')));
    }

    /** What is known here already: what was written for a line in money, for how much of it installation or a stage stands, and with which line it is one. */
    private function written(): Builder
    {
        $rows = [];
        $zero = Debts::sum([]);
        $at = function (int $line) use (&$rows, $zero): object {
            return $rows[$line] ??= (object) ['root' => $line, 'labour' => $zero, 'spent' => $zero, 'ahead' => $zero, 'early' => $zero];
        };
        foreach ($this->projectIds as $project) {
            $wages = $this->sums->work()->split($project);
            foreach ($wages->lines as $line => $amount) {
                [$at($line)->labour, $at($line)->spent] = [$at($line)->labour->plus($amount), $at($line)->spent->plus($amount)];
            }
            foreach ($wages->ahead as $line => $some) {
                foreach ($some as $one) {
                    [$at($line)->ahead, $at($line)->early] = [BigDecimal::max($at($line)->ahead, $one->volume), $at($line)->early->plus($one->amount)];
                }
            }
            foreach ($this->sums->expenses($project) as $one) {
                if ($one->line !== null) {
                    $at($one->line)->spent = $at($one->line)->spent->plus($one->amount);
                    $at($one->line)->labour = in_array($one->covers, ExpenseCategory::WORK, true) ? $at($one->line)->labour->plus($one->amount) : $at($one->line)->labour;
                }
            }
        }
        foreach ($this->sums->mains() as $line => $main) {
            [$at($line)->root, $at($main)->root] = [$main, $main];
        }
        // One that nobody is: without any row the statement would have no columns either.
        $rows = $rows ?: [0 => $at(0)];
        $values = implode(', ', array_map(fn (int $line, object $row) => "({$line}, {$row->root}, ".Exact::literal($row->labour, 2).', '.Exact::literal($row->spent, 2).', '.Exact::literal($row->ahead).', '.Exact::literal($row->early, 2).')', array_keys($rows), $rows));

        return DB::query()->fromRaw("(values {$values}) as written")->selectRaw('column1 as line_id, 0 as is_reported, 0 as is_moved, 0 as done, 0 as hand, 0 as used, column2 as root, column3 as labour, column4 as spent, column5 as ahead, column6 as early');
    }
}
