<?php

namespace App\Support\Report;

use App\Models\Project;
use App\Models\ReportWork;
use App\Support\Estimate\Totals;
use App\Support\Exact;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** How much of the estimate is done, in sale prices. Counted from approved reports and never stored. */
class Progress
{
    /** More is done than the estimate has now; a line that is gone has nothing. SQLite adds up floats: what is less than half of the last decimal is only that. */
    private const OVER = 'volume - (case when removed_in is null then quantity else 0 end) > 0.00005';

    public BigDecimal $plan;

    public BigDecimal $done;

    /** What is done beyond the estimate as it is now: nobody has agreed to pay for it. */
    public BigDecimal $beyond;

    /** So many lines are done beyond the estimate. */
    public int $exceeded;

    /** So many of them have no sale price: they are not in that sum. */
    public int $unpriced;

    /** @var array<int, BigDecimal> what is done by building: the project is their sum */
    private array $doneIn;

    /** @param ?Totals $estimates of the whole project, if they are counted already */
    public function __construct(Project $project, ?Totals $estimates = null)
    {
        $this->plan = ($estimates ?? Totals::of($project))->sale;
        $volumes = self::approved($project->id, null)->groupBy('estimate_line_id')->select('estimate_line_id')->selectRaw('sum(quantity + extra_quantity) as volume');
        // What went over the estimate does not count in the percent. Work on a line that is not in the estimate any more is all of it beyond.
        $isOver = self::OVER;
        $sites = DB::query()->fromSub($volumes, 'works')->join('estimate_lines', 'estimate_lines.id', '=', 'works.estimate_line_id')->groupBy('site_id')->get(['site_id',
            Exact::money('case when removed_in is not null then 0 when volume < quantity then volume else quantity end', 'sale_price', 'done'),
            Exact::money('case when removed_in is not null then volume when volume > quantity then volume - quantity else 0 end', 'sale_price', 'beyond'),
            DB::raw("count(case when {$isOver} then 1 end) as exceeded, count(case when sale_price is null and {$isOver} then 1 end) as unpriced"),
        ]);
        $this->doneIn = $sites->mapWithKeys(fn (object $site) => [$site->site_id => decimal($site->done)])->all();
        [$this->done, $this->beyond] = array_map(fn (string $sum) => $sites->reduce(fn (BigDecimal $all, object $site) => $all->plus(decimal($site->{$sum})), BigDecimal::zero())->toScale(2), ['done', 'beyond']);
        [$this->exceeded, $this->unpriced] = [(int) $sites->sum('exceeded'), (int) $sites->sum('unpriced')];
    }

    /** Null when there is nothing to divide by: then the page says why, and does not show 0%. */
    public function percent(): ?BigDecimal
    {
        return self::part($this->done, $this->plan);
    }

    /** How much should be done by the schedule, in the same prices. Null where nothing is planned. @param ?BigDecimal $due see Schedule::due() */
    public function planned(?BigDecimal $due): ?BigDecimal
    {
        return $due === null ? null : self::part($due, $this->plan);
    }

    /** @param Totals $estimates of this building alone */
    public function percentOf(int $siteId, Totals $estimates): ?BigDecimal
    {
        return self::part($this->doneIn[$siteId] ?? BigDecimal::zero(), $estimates->sale);
    }

    private static function part(BigDecimal $done, BigDecimal $plan): ?BigDecimal
    {
        if (! $plan->isPositive()) {
            return null;
        }
        $percent = $done->multipliedBy(100)->dividedBy($plan, 1, RoundingMode::HalfUp);

        // 100% is shown only when everything is done.
        return $percent->isEqualTo(100) && $done->isLessThan($plan) ? BigDecimal::of('99.9') : $percent;
    }

    /**
     * Volumes with what went over the estimate. A report that has been corrected gives way to its correction.
     *
     * @param  ?array<int>  $lineIds  null for the whole project
     * @return array<int, BigDecimal> by line of the estimate
     */
    public static function volumes(int $projectId, ?array $lineIds = null, ?int $except = null): array
    {
        return self::sum(self::approved($projectId, $lineIds, $except));
    }

    /**
     * What is done beyond the estimate as it is now, line by line: priced and added up it is $beyond.
     *
     * @param  ?array<int>  $lineIds  null for the whole project
     * @return array<int, BigDecimal> by line of the estimate, only those that have gone over
     */
    public static function over(int $projectId, ?array $lineIds = null): array
    {
        $volumes = self::approved($projectId, $lineIds)->groupBy('estimate_line_id')->select('estimate_line_id', Exact::sum('quantity + extra_quantity', 'total'))->selectRaw('sum(quantity + extra_quantity) as volume');

        return DB::query()->fromSub($volumes, 'works')->join('estimate_lines', 'estimate_lines.id', '=', 'works.estimate_line_id')
            ->whereRaw(self::OVER)->get(['estimate_lines.id', 'total', 'quantity', 'removed_in'])
            ->mapWithKeys(fn (object $line) => [$line->id => decimal($line->total)->minus($line->removed_in === null ? decimal($line->quantity) : 0)])->all();
    }

    /**
     * @param  list<int>  $projectIds
     * @return list<int> those of them where anything is done beyond the estimate, asked in one go
     */
    public static function exceeding(array $projectIds): array
    {
        $volumes = self::approved($projectIds, null)->groupBy('project_id', 'estimate_line_id')->select('project_id', 'estimate_line_id')->selectRaw('sum(quantity + extra_quantity) as volume');

        return DB::query()->fromSub($volumes, 'works')->join('estimate_lines', 'estimate_lines.id', '=', 'works.estimate_line_id')->whereRaw(self::OVER)->distinct()->pluck('project_id')->all();
    }

    /** @return array<int, list<object{id: int, day: string, volume: BigDecimal}>> the approved volumes report by report, by line of the estimate, the first day first */
    public static function reports(int $projectId, array $lineIds): array
    {
        $found = [];
        foreach (self::approved($projectId, $lineIds)->orderBy('work_date')->orderBy('daily_reports.id')->get(['daily_reports.id', 'estimate_line_id', 'work_date', 'quantity', 'extra_quantity']) as $row) {
            $found[$row->estimate_line_id][] = (object) ['id' => $row->id, 'day' => substr($row->work_date, 0, 10), 'volume' => decimal($row->quantity)->plus(decimal($row->extra_quantity))];
        }

        return $found;
    }

    /**
     * How much of some rows of approved reports is in the estimate as it stands today. Approval splits a volume once and for all, see ReportWork::over(), but later the customer agrees to more, or another day is corrected.
     * What has become free goes to the rows that were cut, first to the one that was approved first: no row loses what it has had, and all together they are never more than the estimate.
     *
     * @param  Collection<int, ReportWork>  $works  of one project, with their lines
     * @return array<int, BigDecimal> by the id of the row
     */
    public static function within(int $projectId, Collection $works): array
    {
        $found = $works->mapWithKeys(fn (ReportWork $work) => [$work->id => BigDecimal::of($work->quantity)])->all();
        $cut = $works->filter(fn (ReportWork $work) => $work->over(null)->isPositive());
        if ($cut->isEmpty()) {
            return $found;
        }
        $all = self::approved($projectId, $cut->pluck('estimate_line_id')->unique()->values()->all())->select('estimate_line_id', 'approved_at', 'daily_reports.id', 'quantity', 'extra_quantity');
        $isEarlier = 'others.approved_at < report.approved_at or others.approved_at = report.approved_at and others.id < report.id';
        $taken = DB::query()->fromSub($all, 'others')->join('report_works as mine', 'mine.estimate_line_id', '=', 'others.estimate_line_id')->join('daily_reports as report', 'report.id', '=', 'mine.report_id')->whereIntegerInRaw('mine.id', $cut->modelKeys())
            ->groupBy('mine.id')->get(['mine.id', Exact::sum('others.quantity', 'given'), Exact::sum("case when {$isEarlier} then others.extra_quantity else 0 end", 'earlier')])->keyBy('id');
        foreach ($cut as $work) {
            $free = $work->line->plan()->minus(decimal($taken[$work->id]->given))->minus(decimal($taken[$work->id]->earlier));
            $found[$work->id] = $found[$work->id]->plus(BigDecimal::max(BigDecimal::min($free, $work->over(null)), 0));
        }

        return $found;
    }

    private static function approved(int|array $projectId, ?array $lineIds, ?int $except = null): Builder
    {
        return self::works($projectId, 'approved', $lineIds, $except)
            ->whereNotExists(fn (Builder $query) => $query->from('daily_reports as newer')->whereColumn('newer.corrects_id', 'daily_reports.id')->where('newer.status', 'approved'));
    }

    /**
     * The same volumes day by day.
     *
     * @param  string  $status  "sent" for those that wait for the manager
     * @return array<int, array<string, BigDecimal>> by line of the estimate and day, the first day first
     */
    public static function days(int $projectId, array $lineIds, string $status = 'approved'): array
    {
        $days = [];
        $works = $status === 'sent' ? self::sent($projectId, $lineIds) : self::approved($projectId, $lineIds);
        foreach ($works->groupBy('estimate_line_id', 'work_date')->orderBy('work_date')->get(['estimate_line_id', 'work_date', Exact::sum('quantity + extra_quantity', 'volume')]) as $row) {
            $days[$row->estimate_line_id][substr($row->work_date, 0, 10)] = decimal($row->volume);
        }

        return $days;
    }

    /** Sent and not approved yet. */
    public static function waiting(int $projectId, array $lineIds, ?int $except = null): array
    {
        return self::sum(self::sent($projectId, $lineIds, $except));
    }

    /** @return Collection<int, object{estimate_line_id: int, site_id: int, volume: string}> the same since a day, by line and by the building that the report is about, the first day first */
    public static function sentIn(int $projectId, array $lineIds, string $since): Collection
    {
        return self::sent($projectId, $lineIds)->where('work_date', '>=', $since)->groupBy('estimate_line_id', 'site_id', 'work_date')->orderBy('work_date')->orderBy('site_id')->get(['estimate_line_id', 'site_id', Exact::sum('quantity + extra_quantity', 'volume')]);
    }

    /** A correction adds nothing: it only replaces. */
    private static function sent(int $projectId, array $lineIds, ?int $except = null): Builder
    {
        return self::works($projectId, 'sent', $lineIds, $except)->whereNull('daily_reports.corrects_id');
    }

    private static function works(int|array $projectId, string $status, ?array $lineIds, ?int $except): Builder
    {
        // Thousands of reports are approved, and SQLite would ask every one of them for each of the lines: so the lines choose. Only a few reports wait.
        $project = aside('daily_reports.project_id', $byLine = $lineIds !== null && $status === 'approved');

        return DB::table('report_works')->join('daily_reports', 'daily_reports.id', '=', 'report_works.report_id')
            ->when(is_array($projectId), fn (Builder $query) => $query->whereIn($project, $projectId), fn (Builder $query) => $query->where($project, $projectId))->where('daily_reports.status', $status)
            ->when($lineIds !== null, fn (Builder $query) => $query->whereIntegerInRaw(aside('estimate_line_id', ! $byLine), $lineIds))
            ->when($except, fn (Builder $query) => $query->where('daily_reports.id', '!=', $except));
    }

    private static function sum(Builder $works): array
    {
        return $works->groupBy('estimate_line_id')->get(['estimate_line_id', Exact::sum('quantity + extra_quantity', 'volume')])
            ->mapWithKeys(fn (object $row) => [$row->estimate_line_id => decimal($row->volume)])->all();
    }
}
