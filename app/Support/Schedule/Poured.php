<?php

namespace App\Support\Schedule;

use App\Models\Project;
use App\Models\ScheduleMaterial;
use App\Support\Exact;
use App\Support\Supply\DirectUse;
use App\Support\Supply\Supply;
use Brick\Math\BigDecimal;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;

/**
 * Concrete is used up the moment it comes, and the report that counts the work follows later: in the evening, on the next day, or from another foreman. The work has had it all the same,
 * or somebody would be told to buy it once more. So what was poured is followed day by day until a report has counted it.
 */
class Poured
{
    /** @var array<string, array<int, array<string, object{all: BigDecimal, left: BigDecimal, isOpen: bool}>>> by heap, building and day: what was poured, and what of it no report has counted */
    private array $days = [];

    /**
     * @param  Collection<int, object>  $rows  see DirectUse::byDay()
     * @param  array<string, string>  $heaps  by position
     */
    private function __construct(Collection $rows, array $heaps)
    {
        foreach ($rows as $row) {
            $poured = $this->days[$heaps[Supply::ref($row)]][$row->site_id][$row->day] ??= (object) ['all' => BigDecimal::zero(), 'left' => BigDecimal::zero(), 'isOpen' => (bool) $row->is_open];
            $poured->all = $poured->left = $poured->all->plus(decimal($row->quantity));
        }
    }

    /**
     * What the works have had although no report says so yet.
     *
     * @param  array<string, string>  $heaps  by position, see WorkMaterial::heaps()
     * @param  bool  $isWhole  whether these are all the materials that the works of the project need
     * @return array<string, array<int, BigDecimal>> by heap and building
     */
    public static function uncounted(Project $project, array $heaps, bool $isWhole): array
    {
        $rows = DirectUse::byDay($project->id, $isWhole ? null : array_map(strval(...), array_keys($heaps)))->filter(fn (object $row) => isset($heaps[Supply::ref($row)]));
        if ($rows->isEmpty()) {
            return [];
        }
        $heaps = array_intersect($heaps, $rows->map(fn (object $row) => $heaps[Supply::ref($row)])->unique()->all());
        $reports = self::reports($project, $heaps, $since = $rows->first()->day);
        if ($reports->isNotEmpty() && $reports->last()->day > $since) {
            // The report of a later day is first of all about what was poured on that day, and that day may be settled already.
            $rows = DirectUse::byDay($project->id, array_map(strval(...), array_keys($heaps)), $since);
        }
        $poured = new self($rows, $heaps);
        $reports->each(fn (object $report) => $poured->count($report));

        return $poured->left();
    }

    /**
     * What the approved reports say of the works that need these materials, whether something of them is still to be done or not.
     *
     * @param  array<string, string>  $heaps  by position
     * @return Collection<int, object{heap: string, day: string, sites: list<int>, quantity: BigDecimal}> how much of a material the work of a day needs, and in which buildings it may have been poured. The first day first
     */
    private static function reports(Project $project, array $heaps, string $since): Collection
    {
        $rows = ScheduleMaterial::query()->tap(fn ($query) => Supply::only($query->getQuery(), 'schedule_materials', array_map(strval(...), array_keys($heaps))))->join('schedule_tasks', 'schedule_tasks.id', '=', 'schedule_materials.task_id')
            ->join('estimate_lines', 'estimate_lines.id', '=', 'schedule_tasks.estimate_line_id')->join('report_works', 'report_works.estimate_line_id', '=', 'schedule_tasks.estimate_line_id')
            ->join('daily_reports', 'daily_reports.id', '=', 'report_works.report_id')->where(aside('schedule_tasks.project_id'), $project->id)->whereNotNull('schedule_tasks.quantity')
            ->where('daily_reports.status', 'approved')->where('work_date', '>=', $since)
            ->whereNotExists(fn (Builder $query) => $query->from('daily_reports as newer')->whereColumn('newer.corrects_id', 'daily_reports.id')->where('newer.status', 'approved'))
            ->groupBy('schedule_materials.id', 'schedule_tasks.estimate_line_id', 'schedule_tasks.removed_in', 'estimate_lines.site_id', 'daily_reports.site_id', 'work_date')
            ->orderByRaw('case when schedule_tasks.removed_in is null then 0 else 1 end')->orderBy('task_id')->orderBy('schedule_materials.id')
            ->select(['schedule_materials.*', 'schedule_tasks.estimate_line_id as work_line', 'estimate_lines.site_id as work_site', 'daily_reports.site_id as report_site', 'work_date', Exact::sum('report_works.quantity + extra_quantity', 'volume')])->get()->toBase();
        [$general, $tasks] = [$project->sites->first(fn ($site) => $site->isGeneral())?->id, []];

        return $rows->map(function (ScheduleMaterial $row) use ($heaps, $general, &$tasks) {
            $heap = $heaps[$row->ref()];
            // A line may be divided among several works, and its reports do not say which of them it was. All of them need the same for a cubic metre, so one speaks for the others.
            if (($tasks["{$heap} {$row->work_line}"] ??= $row->task_id) !== $row->task_id) {
                return null;
            }

            // A work of the general area is done in all the buildings, and the receipt names either the area or the building.
            return (object) [
                'heap' => $heap, 'day' => substr($row->work_date, 0, 10), 'quantity' => $row->neededFor(decimal($row->volume)),
                'sites' => $row->work_site === $general ? array_values(array_unique([$row->work_site, $row->report_site])) : [$row->work_site], 'isLast' => $row->work_site === $general,
            ];
        })->filter()->sortBy(fn (object $report) => [$report->day, $report->isLast])->values();
    }

    /** One report after the other. What was poured on its own day comes first, and then what is still open from the days before. */
    private function count(object $report): void
    {
        $rest = $report->quantity;
        foreach ([true, false] as $isSameDay) {
            foreach ($report->sites as $site) {
                foreach ($this->days[$report->heap][$site] ?? [] as $day => $poured) {
                    if ($isSameDay ? $day === $report->day : $poured->isOpen && $day < $report->day) {
                        $some = BigDecimal::min($rest, $poured->left);
                        [$rest, $poured->left] = [$rest->minus($some), $poured->left->minus($some)];
                    }
                }
            }
        }
    }

    /** @return array<string, array<int, BigDecimal>> what no report has counted, by heap and building */
    private function left(): array
    {
        $found = [];
        foreach ($this->days as $heap => $sites) {
            foreach ($sites as $site => $days) {
                foreach ($days as $poured) {
                    // A little more is poured than the plan says. Once a report has counted nearly all of it, nobody will count the rest.
                    if ($poured->isOpen && $poured->left->multipliedBy(10)->isGreaterThan($poured->all)) {
                        $found[$heap][$site] = $poured->left->plus($found[$heap][$site] ?? 0);
                    }
                }
            }
        }

        return $found;
    }
}
