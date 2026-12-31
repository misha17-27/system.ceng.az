<?php

namespace App\Support\Labour;

use App\Models\Accrual;
use App\Models\Attendance;
use App\Models\Deal;
use App\Models\Performer;
use App\Models\Project;
use App\Models\User;
use App\Support\Money\Debts;
use App\Support\Schedule\Workdays;
use App\Support\Text;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** The pay of a month: of() counts it from the marks and writes nothing, confirm() writes it. Whoever is paid by the day may be confirmed every week. */
class Salary
{
    /** Why a working day, or half of it, is taken off. */
    public const ELSEWHERE = 'Başqa layihədə';

    public const LEAVE_ELSEWHERE = 'Məzuniyyət başqa layihədə hesablanır';

    /**
     * One row for the terms of everybody who is paid by the month or by the day and was there in that month.
     * days, of: how many days count, and out of how many; missed: the days that are taken off, with share and why; unmarked: working days up to today of which nobody has said anything;
     * elsewhere: he has a salary in another project, too; price: null if nobody has written it, or if there were two; accrual: what was confirmed for this month already, only of a salary;
     * marks: the marks that a day wage would pay for; from, to: the days it is for; isReady: it may be confirmed today; asksTick: he is paid by the calendar here and has a salary elsewhere, so somebody has to say so for him alone.
     *
     * @param  Carbon  $month  any day of it
     * @return array<int, object{deal: object, days: BigDecimal, of: int, missed: array<string, object{share: BigDecimal, why: string}>, unmarked: list<string>, elsewhere: bool, price: ?BigDecimal, amount: ?BigDecimal, accrual: ?int, marks: list<int>, from: string, to: string, isReady: bool, asksTick: bool}> by terms
     */
    public static function of(int $projectId, Carbon $month): array
    {
        [$from, $to] = [$month->copy()->startOfMonth()->format('Y-m-d'), $month->copy()->endOfMonth()->format('Y-m-d')];
        $deals = self::within($from, $to)->where('project_id', $projectId)->whereIn('kind', Deal::TIME)->whereNotNull('performer_id')->orderBy('id')->get()->keyBy('id');
        if ($deals->isEmpty()) {
            return [];
        }
        $people = $deals->pluck('performer_id')->unique()->values()->all();
        $rates = DB::table('deal_rates')->whereIntegerInRaw('deal_id', $deals->keys()->all())->whereNull('replaced_at')->orderBy('starts_on')->get(['deal_id', 'starts_on', 'price'])->groupBy('deal_id');
        $confirmed = DB::table('accruals')->whereIntegerInRaw('deal_id', $deals->keys()->all())->whereNotNull('month_days')->whereIn('status', Accrual::LIVE)->where('from_on', '>=', $from)->where('from_on', '<', day_after($to))->pluck('id', 'deal_id');
        $elsewhere = self::within($from, $to)->where('project_id', '!=', $projectId)->where('kind', 'month')->whereIntegerInRaw('performer_id', $people)->get(['id', 'performer_id', 'starts_on', 'ends_on'])->groupBy('performer_id');
        $marks = [];
        foreach (DB::table('attendances')->whereIntegerInRaw('performer_id', $people)->where('work_date', '>=', $from)->where('work_date', '<', day_after($to))->get() as $mark) {
            $marks[$mark->performer_id][substr($mark->work_date, 0, 10)][$mark->project_id] = $mark;
        }
        [$holidays, $leave] = self::daysOff($people, $from, $to);
        $days = [];
        for ($day = Carbon::parse($from); $day->format('Y-m-d') <= $to; $day->addDay()) {
            $days[] = $day->format('Y-m-d');
        }
        $working = array_values(array_filter($days, fn (string $day) => Workdays::isWorkday($day) && ! isset($holidays[$day])));

        return $deals->map(function (object $deal) use ($projectId, $rates, $confirmed, $elsewhere, $marks, $leave, $days, $working, $from, $to) {
            $row = (object) [
                'deal' => $deal, 'days' => BigDecimal::zero(), 'of' => count($working), 'missed' => [], 'unmarked' => [], 'elsewhere' => isset($elsewhere[$deal->performer_id]), 'price' => null, 'amount' => null,
                'accrual' => $confirmed[$deal->id] ?? null, 'marks' => [], 'from' => max($from, substr($deal->starts_on, 0, 10)), 'to' => $deal->ends_on === null ? $to : min($to, substr($deal->ends_on, 0, 10)), 'isReady' => false, 'asksTick' => false,
            ];
            $price = fn (string $day): ?string => $rates->get($deal->id)?->last(fn (object $rate) => substr($rate->starts_on, 0, 10) <= $day)?->price;
            $mine = $marks[$deal->performer_id] ?? [];
            $deal->kind === 'day' ? self::byDays($row, $mine, $projectId, $price)
                : self::byMonth($row, $mine, $projectId, $price($row->to), $leave[$deal->performer_id] ?? [], $elsewhere->get($deal->performer_id, collect()), $days, $working);

            return $row;
        })->all();
    }

    /**
     * Months whose time has come and that nobody has confirmed for everybody: they are over, or somebody has left. On its last day a month counts as over. A day wage waits as soon as its month does.
     *
     * @return list<string> the first day of each, the latest first
     */
    public static function open(int $projectId): array
    {
        [$today, $month] = [today()->format('Y-m-d'), today()->startOfMonth()];
        // The first day of all that is not over yet.
        $next = (today()->isLastOfMonth() ? $month->copy()->addMonth() : $month)->format('Y-m-d');
        $ofMonths = fn (Builder $query) => $query->whereNotNull('month_days')->whereIn('status', Accrual::LIVE);
        $deals = DB::table('deals')->where('project_id', $projectId)->whereIn('kind', Deal::TIME)->whereNotNull('performer_id')->where('starts_on', '<', day_after($today))
            ->where(fn (Builder $last) => $last->whereNull('ends_on')->orWhereColumn('ends_on', '>=', 'starts_on'))
            ->select(['id', 'kind', 'starts_on', 'ends_on'])->selectSub($ofMonths(DB::table('accruals')->whereColumn('deal_id', 'deals.id')->selectRaw('count(*)')), 'confirmed')->get();
        [$salaries, $wages] = $deals->partition(fn (object $deal) => $deal->kind === 'month');
        $due = [];
        foreach ($salaries as $deal) {
            $end = $deal->ends_on !== null && $deal->ends_on < day_after($today) ? day_after(substr($deal->ends_on, 0, 10)) : $next;
            for ($at = Carbon::parse($deal->starts_on)->startOfMonth(), $months = []; $at->format('Y-m-d') < $end; $at->addMonth()) {
                $months[$at->format('Y-m-d')] = true;
            }
            if (count($months) > $deal->confirmed) {
                $due[$deal->id] = $months;
            }
        }
        foreach ($due === [] ? [] : $ofMonths(DB::table('accruals')->whereIntegerInRaw('deal_id', array_keys($due)))->get(['deal_id', 'from_on']) as $accrual) {
            unset($due[$accrual->deal_id][substr($accrual->from_on, 0, 7).'-01']);
        }
        // By the numbers of the terms: otherwise SQLite goes through the marks of all projects.
        $days = $wages->isEmpty() ? collect() : DB::table('deals')->join('attendances', fn ($join) => $join->on('attendances.project_id', '=', 'deals.project_id')->on('attendances.performer_id', '=', 'deals.performer_id')->on('attendances.work_date', '>=', 'deals.starts_on'))
            ->whereIntegerInRaw('deals.id', $wages->pluck('id')->all())->whereNull('attendances.accrual_id')->where('attendances.share', '>', 0)
            ->where(fn (Builder $last) => $last->whereNull('deals.ends_on')->orWhereColumn('attendances.work_date', '<=', 'deals.ends_on'))
            ->where(fn (Builder $over) => $over->where('attendances.work_date', '<', $next)->orWhere('deals.ends_on', '<', day_after($today)))->distinct()->pluck('attendances.work_date');
        $open = $days->map(fn (string $day) => substr($day, 0, 7).'-01')->all();
        foreach ($due as $months) {
            array_push($open, ...array_keys($months));
        }
        rsort($open);

        return array_values(array_unique($open));
    }

    /** From the first month in which anybody was paid by the month or by the day to the last one, or to this one. @return list<string> the first day of each, the latest first */
    public static function months(int $projectId): array
    {
        $all = DB::table('deals')->where('project_id', $projectId)->whereIn('kind', Deal::TIME)->whereNotNull('performer_id')->where(fn (Builder $last) => $last->whereNull('ends_on')->orWhereColumn('ends_on', '>=', 'starts_on'))
            ->selectRaw('min(starts_on) as first_day, max(coalesce(ends_on, ?)) as last_day', [today()->format('Y-m-d')])->first();
        if ($all->first_day === null) {
            return [];
        }
        [$months, $last] = [[], min(substr($all->last_day, 0, 10), today()->format('Y-m-d'))];
        for ($at = Carbon::parse($all->first_day)->startOfMonth(); $at->format('Y-m-d') <= $last; $at->addMonth()) {
            $months[] = $at->format('Y-m-d');
        }

        return array_reverse($months);
    }

    /** Terms that have some of these days. Those that end before they begin have none. */
    private static function within(string $from, string $to)
    {
        return DB::table('deals')->where('starts_on', '<', day_after($to))->where(fn ($last) => $last->whereNull('ends_on')->orWhere(fn ($end) => $end->where('ends_on', '>=', $from)->whereColumn('ends_on', '>=', 'starts_on')));
    }

    /** @return array{array<string, true>, array<int, array<string, true>>} the holidays of the company, and the leave and illness of these people */
    private static function daysOff(array $people, string $from, string $to): array
    {
        [$holidays, $leave] = [[], []];
        $all = DB::table('days_off')->where('starts_on', '<', day_after($to))->where('ends_on', '>=', $from)->whereNull('person_id')
            ->where(fn ($whose) => $whose->whereNull('performer_id')->orWhereIntegerInRaw('performer_id', $people))->get(['performer_id', 'starts_on', 'ends_on']);
        foreach ($all as $off) {
            for ($day = Carbon::parse(max($from, substr($off->starts_on, 0, 10))); $day->format('Y-m-d') <= min($to, substr($off->ends_on, 0, 10)); $day->addDay()) {
                $off->performer_id === null ? $holidays[$day->format('Y-m-d')] = true : $leave[$off->performer_id][$day->format('Y-m-d')] = true;
            }
        }

        return [$holidays, $leave];
    }

    /** What he was there for and nobody has paid yet, every day at its own price. Of a crew the price is that of one person. */
    private static function byDays(object $row, array $mine, int $projectId, callable $price): void
    {
        [$sum, $prices, $today] = [BigDecimal::zero(), [], today()->format('Y-m-d')];
        ksort($mine);
        foreach ($mine as $day => $places) {
            $mark = $places[$projectId] ?? null;
            if ($mark === null || $mark->accrual_id !== null || $day < $row->from || $day > min($row->to, $today)) {
                continue;
            }
            $count = decimal($mark->share)->multipliedBy($mark->people ?? 1);
            if ($count->isZero()) {
                continue;
            }
            [$row->from, $row->marks] = [$row->marks === [] ? $day : $row->from, [...$row->marks, $mark->id]];
            [$last, $row->days, $each] = [$day, $row->days->plus($count), $price($day)];
            $sum = $sum === null || $each === null ? null : $sum->plus($count->multipliedBy(decimal($each)));
            $prices[$each === null ? '' : (string) decimal($each)] = $each;
        }
        $row->to = $last ?? $row->to;
        $row->price = count($prices) === 1 && $sum !== null ? decimal(reset($prices)) : null;
        [$row->amount, $row->isReady] = [$sum?->toScale(2, RoundingMode::HalfUp), $sum !== null && $row->marks !== []];
    }

    /**
     * Only what is known to be missed is taken off: a day that nobody has marked is no absence. But whoever has a salary in two projects would be paid for it twice, so for him it counts nowhere until somebody has marked it.
     *
     * @param  array<string, array<int, object>>  $mine  his marks in all projects by day and project
     * @param  array<string, true>  $leave
     * @param  Collection<int, object>  $others  his salaries in other projects
     */
    private static function byMonth(object $row, array $mine, int $projectId, ?string $price, array $leave, Collection $others, array $days, array $working): void
    {
        [$row->price, $today] = [$price === null ? null : decimal($price), today()->format('Y-m-d')];
        $isHis = fn (string $day) => $day >= $row->from && $day <= $row->to;
        if ($row->deal->month_rule === 'calendar') {
            [$row->of, $row->days, $row->asksTick] = [count($days), BigDecimal::of(count(array_filter($days, $isHis))), $row->elsewhere];
        }
        foreach ($row->deal->month_rule === 'calendar' ? [] : array_filter($working, $isHis) as $day) {
            $second = $others->filter(fn (object $other) => substr($other->starts_on, 0, 10) <= $day && ($other->ends_on === null || substr($other->ends_on, 0, 10) >= $day));
            $here = $mine[$day][$projectId] ?? null;
            $there = Debts::sum(array_map(fn (object $mark) => decimal($mark->share), array_diff_key($mine[$day] ?? [], [$projectId => true])));
            [$missed, $why] = match (true) {
                // A mark says more than a leave that was written before.
                $here !== null => [BigDecimal::one()->minus(decimal($here->share)), $there->isPositive() ? self::ELSEWHERE : Attendance::SHARES[decimal($here->share)->isZero() ? '0' : '0.5']],
                $there->isPositive() => [$second->isNotEmpty() ? BigDecimal::one() : BigDecimal::min($there, 1), self::ELSEWHERE],
                // Two salaries do not both pay for one leave: the project where he was written first does.
                isset($leave[$day]) => $second->contains(fn (object $other) => $other->id < $row->deal->id) ? [BigDecimal::one(), self::LEAVE_ELSEWHERE] : [BigDecimal::zero(), ''],
                $second->isNotEmpty() => [BigDecimal::one(), self::ELSEWHERE],
                default => [BigDecimal::zero(), ''],
            };
            if ($here === null && ! isset($leave[$day]) && $there->isLessThan(1) && $day <= $today) {
                $row->unmarked[] = $day;
            }
            $row->days = $row->days->plus(BigDecimal::one()->minus($missed));
            if ($missed->isPositive()) {
                $row->missed[$day] = (object) ['share' => $missed, 'why' => $why];
            }
        }
        // One rounding, at the end. A month of nothing but holidays is paid like any other.
        $row->amount = match (true) {
            $row->price === null => null,
            $row->of === 0 => $row->price->toScale(2, RoundingMode::HalfUp),
            default => $row->price->multipliedBy($row->days)->dividedBy($row->of, 2, RoundingMode::HalfUp),
        };
        $row->isReady = $row->accrual === null && $row->price !== null && $row->to <= $today;
    }

    /** A mark of what the list says: whoever confirms it has seen these sums and days. @param array<int, object> $rows see of() */
    public static function version(array $rows): string
    {
        return seen(array_map(fn (object $row) => [$row->deal->id, (string) $row->days, (string) $row->amount, $row->unmarked, array_keys($row->missed), $row->accrual, $row->isReady], array_values($rows)));
    }

    /**
     * Confirms everybody of the list whose days are over. Nobody waits for the others: whoever has to stay is named.
     *
     * @param  list<int>  $ticked  terms that asked for a tick of their own and got it, see asksTick
     * @param  bool  $unmarkedWorked  days that nobody has marked count as worked
     * @param  string  $version  see version()
     * @return object{done: int, left: list<string>}
     */
    public function confirm(Project $project, User $user, Carbon $month, array $ticked, bool $unmarkedWorked, string $version): object
    {
        return Labour::change($project, function () use ($project, $user, $month, $ticked, $unmarkedWorked, $version) {
            // He may be marked or confirmed in another project at this moment, and that one waits here.
            self::hold(DB::table('deals')->where('project_id', $project->id)->whereIn('kind', Deal::TIME)->whereNotNull('performer_id')->distinct()->pluck('performer_id')->all());
            $rows = self::of($project->id, $month);
            $names = Performer::whereIntegerInRaw('id', array_map(fn (object $row) => $row->deal->performer_id, $rows))->pluck('name', 'id');
            [$ready, $left] = [[], []];
            foreach ($rows as $id => $row) {
                $problem = self::problem($row, in_array($id, $ticked, true), $unmarkedWorked);
                if ($problem !== null) {
                    $left[] = "{$names[$row->deal->performer_id]}: {$problem}";
                } elseif ($row->isReady) {
                    $ready[(string) Str::uuid()] = $row;
                }
            }
            if ($ready) {
                // Pressed twice nothing is written any more, and then no colleague is to blame for the list that has changed.
                if (self::version($rows) !== $version) {
                    throw ValidationException::withMessages(['project' => 'Siz baxarkən qeydlər və ya qiymətlər dəyişib. Aşağıda indiki siyahıdır: yoxlayın və yenidən təsdiqləyin.']);
                }
                $this->write($project, $user, $ready);
                $title = Accrual::monthName($month->month, $month->year);
                $named = fn (array $rows, callable $text) => Text::some(array_values(array_map(fn (object $row) => $names[$row->deal->performer_id].$text($row), $rows)), 20);
                $unmarked = array_filter($ready, fn (object $row) => $row->unmarked !== []);
                journal("{$title} üzrə maaşlar təsdiqləndi: ".$named($ready, fn () => '').($unmarked ? '. Qeyd olunmayan günlər işlənmiş sayılıb: '.$named($unmarked, fn (object $row) => ', '.count($row->unmarked).' gün') : ''), $project);
            }

            return (object) ['done' => count($ready), 'left' => $left];
        });
    }

    /** What has to be done before this row can be confirmed. Null if nothing, or if its time has not come. */
    private static function problem(object $row, bool $isTicked, bool $unmarkedWorked): ?string
    {
        $isDue = $row->deal->kind === 'day' ? $row->marks !== [] : $row->accrual === null && $row->to <= today()->format('Y-m-d');
        $days = fn () => Text::some(array_map(fn (string $day) => Carbon::parse($day)->format('d.m.Y'), $row->unmarked), 5);

        return match (true) {
            ! $isDue => null,
            $row->amount === null => 'qiymət yazılmayıb',
            $row->unmarked !== [] && $row->elsewhere => "başqa layihədə də maaşı var. Bu günlərdə harada işlədiyini qeyd edin: {$days()}",
            $row->unmarked !== [] && ! $unmarkedWorked => count($row->unmarked).' gün qeyd olunmayıb',
            $row->asksTick && ! $isTicked => 'başqa layihədə də maaşı var. Onun sətrini ayrıca işarələyin',
            default => null,
        };
    }

    /** @param array<string, object> $rows by the key that finds them again */
    private function write(Project $project, User $user, array $rows): void
    {
        $new = [];
        foreach ($rows as $key => $row) {
            $new[] = [
                'project_id' => $project->id, 'deal_id' => $row->deal->id, 'from_on' => "{$row->from} 00:00:00", 'to_on' => "{$row->to} 00:00:00", 'posted_on' => "{$row->to} 00:00:00", 'quantity' => (string) $row->days, 'month_days' => $row->deal->kind === 'month' ? $row->of : null,
                'price' => $row->price === null ? null : (string) $row->price, 'amount' => (string) $row->amount, 'status' => 'confirmed', 'user_id' => $user->id, 'decided_by' => $user->id, 'decided_at' => now(), 'form_key' => $key, 'created_at' => now(), 'updated_at' => now(),
            ];
        }
        DB::table('accruals')->insert($new);
        if ($marks = array_merge(...array_values(array_map(fn (object $row) => $row->marks, $rows)))) {
            // A day that is paid for does not change any more. On one day nobody has two day wages in a project, so the day says which of them it is.
            $which = DB::table('accruals')->join('deals', 'deals.id', '=', 'accruals.deal_id')->whereIn('accruals.form_key', array_keys($rows))->where('deals.kind', 'day')
                ->whereColumn('deals.performer_id', 'attendances.performer_id')->whereColumn('accruals.from_on', '<=', 'attendances.work_date')->whereColumn('accruals.to_on', '>=', 'attendances.work_date')->select('accruals.id');
            DB::table('attendances')->whereIntegerInRaw('id', $marks)->update(['accrual_id' => $which]);
        }
    }

    /** Two projects may write about one person at the same moment: the second one waits here. @param array<int> $performerIds */
    public static function hold(array $performerIds): void
    {
        DB::table('performers')->whereIntegerInRaw('id', $performerIds)->orderBy('id')->lockForUpdate()->get(['id']);
    }
}
