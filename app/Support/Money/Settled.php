<?php

namespace App\Support\Money;

use App\Support\Exact;
use Brick\Math\BigDecimal;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * How it stands with the customer: the contract, its approved changes and the money, all of them not later than one day. For all projects of a page at once.
 * Every operation counts on its own day, and what was turned back since goes back on the day of that: so a day that is over does not change.
 */
class Settled
{
    /** What the customer has paid and what was given back to him. */
    public const KINDS = ['customer_income', 'customer_refund'];

    /** What one operation has added to the money of the customer. A reversal takes its own first operation back. */
    private const CAME = "case when (kind = 'customer_income') = (reverses_id is null) then amount else -amount end";

    /** @var array<int, object> */
    private array $found = [];

    /**
     * @param  list<int>  $projectIds
     * @param  ?string  $day  null for today
     */
    public function __construct(array $projectIds, ?string $day = null)
    {
        $end = $day === null ? null : day_after($day);
        $until = fn (Builder $query, string $column) => $query->when($end !== null, fn (Builder $query) => $query->where($column, '<', $end));
        $first = $until(DB::table('contracts')->whereIntegerInRaw('project_id', $projectIds), 'dated_on')->pluck('amount', 'project_id');
        $changes = $until(DB::table('changes')->whereIntegerInRaw('project_id', $projectIds)->where('status', 'approved'), 'decided_at')->groupBy('project_id')->get(['project_id', Exact::sum('amount', 'amount')])->pluck('amount', 'project_id');
        $came = $until(self::money($projectIds), 'happened_on')->groupBy('project_id')->get(['project_id', Exact::sum(self::CAME, 'amount')])->pluck('amount', 'project_id');
        foreach ($projectIds as $id) {
            $this->found[$id] = self::settle(isset($first[$id]) ? decimal($first[$id]) : null, decimal($changes[$id] ?? 0), decimal($came[$id] ?? 0));
        }
    }

    public static function money(array $projectIds): Builder
    {
        return DB::table('money_operations')->whereIntegerInRaw('project_id', $projectIds)->whereIn('kind', self::KINDS);
    }

    private static function settle(?BigDecimal $first, BigDecimal $changes, BigDecimal $came): object
    {
        [$first, $changes, $came] = [$first?->toScale(2), $changes->toScale(2), $came->toScale(2)];
        $now = $first?->plus($changes);
        $rest = $now?->minus($came);

        return (object) ['first' => $first, 'changes' => $first === null ? null : $changes, 'now' => $now, 'came' => $came, 'rest' => $rest === null ? null : BigDecimal::max($rest, Debts::sum([])), 'extra' => $rest === null ? null : BigDecimal::max($rest->negated(), Debts::sum([]))];
    }

    /** @return object{first: ?BigDecimal, changes: ?BigDecimal, now: ?BigDecimal, came: BigDecimal, rest: ?BigDecimal, extra: ?BigDecimal} "rest" is still to come by the contract, "extra" has come beyond it. Null: nothing was signed by that day */
    public function of(int $projectId): object
    {
        return $this->found[$projectId];
    }

    /** The least that the customer has paid net of what he got back, at the end of any day from this one on. So much can be given back to him on this day. */
    public static function lowest(int $projectId, string $day): BigDecimal
    {
        $sum = fn (Builder $query) => decimal($query->first([Exact::sum(self::CAME, 'amount')])->amount)->toScale(2);
        $lowest = $all = $sum(self::money([$projectId])->where('happened_on', '<', day_after($day)));
        foreach (self::money([$projectId])->where('happened_on', '>=', day_after($day))->groupBy('happened_on')->orderBy('happened_on')->get([Exact::sum(self::CAME, 'amount')]) as $row) {
            $lowest = BigDecimal::min($lowest, $all = $all->plus(decimal($row->amount)->toScale(2)));
        }

        return $lowest;
    }
}
