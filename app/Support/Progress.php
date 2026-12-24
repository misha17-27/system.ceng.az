<?php

namespace App\Support;

use App\Models\EstimateLine;
use App\Models\Project;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** How much of the estimate is done, in sale prices. Counted from approved reports and never stored. */
class Progress
{
    public BigDecimal $plan;

    public BigDecimal $done;

    /** @param ?Totals $estimates of the whole project, if they are counted already */
    public function __construct(Project $project, ?Totals $estimates = null)
    {
        $this->plan = ($estimates ?? Totals::of($project))->sale;
        $this->done = BigDecimal::zero();
        $volumes = self::volumes($project->id);
        // Work on a line that is not in the estimate any more is in neither of the two sums.
        $lines = EstimateLine::whereNull('removed_in')->whereIn('id', self::works($project->id, 'approved', null, null)->select('estimate_line_id'));
        foreach ($lines->get(['id', 'quantity', 'sale_price']) as $line) {
            // What went over the estimate does not count.
            $this->done = $this->done->plus($line->saleOf(BigDecimal::min($volumes[$line->id] ?? 0, $line->quantity)));
        }
    }

    /** Null when there is nothing to divide by: then the page says why, and does not show 0%. */
    public function percent(): ?BigDecimal
    {
        if (! $this->plan->isPositive()) {
            return null;
        }
        $percent = $this->done->multipliedBy(100)->dividedBy($this->plan, 1, RoundingMode::HalfUp);

        // 100% is shown only when everything is done.
        return $percent->isEqualTo(100) && $this->done->isLessThan($this->plan) ? BigDecimal::of('99.9') : $percent;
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

    private static function approved(int $projectId, ?array $lineIds, ?int $except = null): Builder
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
        foreach ($works->orderBy('work_date')->get(['estimate_line_id', 'quantity', 'extra_quantity', 'work_date'])->groupBy(fn (object $row) => substr($row->work_date, 0, 10)) as $day => $rows) {
            foreach (self::added($rows) as $line => $volume) {
                $days[$line][$day] = $volume;
            }
        }

        return $days;
    }

    /** Sent and not approved yet. */
    public static function waiting(int $projectId, array $lineIds, ?int $except = null): array
    {
        return self::sum(self::sent($projectId, $lineIds, $except));
    }

    /** A correction adds nothing: it only replaces. */
    private static function sent(int $projectId, array $lineIds, ?int $except = null): Builder
    {
        return self::works($projectId, 'sent', $lineIds, $except)->whereNull('daily_reports.corrects_id');
    }

    private static function works(int $projectId, string $status, ?array $lineIds, ?int $except): Builder
    {
        return DB::table('report_works')->join('daily_reports', 'daily_reports.id', '=', 'report_works.report_id')
            ->where('daily_reports.project_id', $projectId)->where('daily_reports.status', $status)
            ->when($lineIds !== null, fn (Builder $query) => $query->whereIn('estimate_line_id', $lineIds))
            ->when($except, fn (Builder $query) => $query->where('daily_reports.id', '!=', $except));
    }

    private static function sum(Builder $works): array
    {
        return self::added($works->get(['estimate_line_id', 'quantity', 'extra_quantity']));
    }

    private static function added(iterable $rows): array
    {
        $sums = [];
        foreach ($rows as $row) {
            $sums[$row->estimate_line_id] = ($sums[$row->estimate_line_id] ?? BigDecimal::zero())->plus(decimal($row->quantity))->plus(decimal($row->extra_quantity));
        }

        return $sums;
    }
}
