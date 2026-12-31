<?php

namespace App\Support\Schedule;

use App\Models\Project;
use App\Models\ScheduleMaterial;
use App\Models\ScheduleTask;
use App\Models\Site;
use App\Support\Exact;
use App\Support\Report\Progress;
use App\Support\Supply\DirectUse;
use App\Support\Supply\Supply;
use Brick\Math\BigDecimal;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Concrete is used up the moment it comes, and the report that counts the work follows later: in the evening, on the next day, or from another foreman. The work has had it all the same,
 * or somebody would be told to buy it once more. So what was poured is followed day by day until a report has counted it.
 */
class Poured
{
    /** So many days a report may still come. If nobody has written down by then what was done with it, the work needs it again: it does not say either that it is done. */
    private const DAYS = 7;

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
        $rows = DirectUse::byDay($project->id, $isWhole ? null : array_map(strval(...), array_keys($heaps)), $since = today()->subDays(self::DAYS)->format('Y-m-d'))->filter(fn (object $row) => isset($heaps[Supply::ref($row)]));
        if (! $rows->contains('is_open', 1)) {
            return [];
        }
        $heaps = array_intersect($heaps, $rows->where('is_open', 1)->map(fn (object $row) => $heaps[Supply::ref($row)])->unique()->all());
        $poured = new self($rows->filter(fn (object $row) => isset($heaps[Supply::ref($row)])), $heaps);
        self::reports($project, $heaps, $since)->each(fn (object $report) => $poured->count($report));

        return $poured->left(fn () => self::waiting($project, $since));
    }

    /**
     * What the approved reports say of the works that need these materials, whether something of them is still to be done or not.
     * What still waits for the manager is told() to the works that stand in the schedule. A work that has left it is not among them, so its reports count here from the moment they are sent.
     *
     * @param  array<string, string>  $heaps  by position
     * @return Collection<int, object{heap: string, day: string, sites: list<int>, quantity: BigDecimal}> how much of a material the work of a day needs, and where it may have been poured. The first day first
     */
    private static function reports(Project $project, array $heaps, string $since): Collection
    {
        $refs = array_map(strval(...), array_keys($heaps));
        $rows = ScheduleMaterial::query()->tap(fn ($query) => Supply::only($query->getQuery(), 'schedule_materials', $refs))->join('schedule_tasks', 'schedule_tasks.id', '=', 'schedule_materials.task_id')
            ->join('estimate_lines', 'estimate_lines.id', '=', 'schedule_tasks.estimate_line_id')->join('report_works', 'report_works.estimate_line_id', '=', 'schedule_tasks.estimate_line_id')
            ->join('daily_reports', 'daily_reports.id', '=', 'report_works.report_id')->where(aside('schedule_tasks.project_id'), $project->id)->whereNotNull('schedule_tasks.quantity')
            ->where('work_date', '>=', $since)
            ->where(fn ($query) => $query->where('daily_reports.status', 'approved')->orWhere(fn ($query) => $query->where('daily_reports.status', 'sent')->whereNull('daily_reports.corrects_id')->whereNotExists(
                fn (Builder $query) => $query->from('schedule_tasks as present')->whereColumn('present.estimate_line_id', 'schedule_tasks.estimate_line_id')->whereNull('present.removed_in')->whereNotNull('present.quantity'))))
            ->whereNotExists(fn (Builder $query) => $query->from('daily_reports as newer')->whereColumn('newer.corrects_id', 'daily_reports.id')->where('newer.status', 'approved'))
            ->groupBy('schedule_materials.id', 'schedule_tasks.estimate_line_id', 'schedule_tasks.removed_in', 'estimate_lines.site_id', 'daily_reports.site_id', 'work_date')
            ->orderByRaw('case when schedule_tasks.removed_in is null then 0 else 1 end')->orderBy('task_id')->orderBy('schedule_materials.id')
            ->select(['schedule_materials.*', 'schedule_tasks.estimate_line_id as work_line', 'estimate_lines.site_id as work_site', 'daily_reports.site_id as report_site', 'work_date', Exact::sum('report_works.quantity + extra_quantity', 'volume')])->get()->toBase();
        if ($rows->isEmpty()) {
            return $rows;
        }
        [$tasks, $taken] = [[], self::taken($project, $heaps, $since)];

        return $rows->map(function (ScheduleMaterial $row) use ($heaps, $project, &$tasks) {
            $heap = $heaps[$row->ref()];
            // A line may be divided among several works, and its reports do not say which of them it was. All of them need the same for a cubic metre, so one speaks for the others.
            if (($tasks["{$heap} {$row->work_line}"] ??= $row->task_id) !== $row->task_id) {
                return null;
            }

            return (object) [
                'heap' => $heap, 'day' => substr($row->work_date, 0, 10), 'site' => $row->report_site, 'quantity' => $row->neededFor(decimal($row->volume)), 'isGeneral' => $row->work_site === self::general($project),
                'sites' => self::from($project, $row->work_site, $row->report_site),
            ];
        })->filter()->sortBy(fn (object $report) => [$report->day, $report->isGeneral])->values()->each(function (object $report) use (&$taken) {
            // What the report has taken from the site was not poured.
            $some = BigDecimal::min($report->quantity, $taken[$report->heap][$report->site][$report->day] ?? 0);
            if ($some->isPositive()) {
                [$report->quantity, $taken[$report->heap][$report->site][$report->day]] = [$report->quantity->minus($some), $taken[$report->heap][$report->site][$report->day]->minus($some)];
            }
        });
    }

    private static function general(Project $project): ?int
    {
        return $project->sites->first(fn (Site $site) => $site->isGeneral())?->id;
    }

    /**
     * Where the concrete of a work may have been written down. The receipt names the building or the general area. A work of the general area is done in all the buildings:
     * whoever reports for a building counts its own first, and whoever reports for the area counts them all.
     *
     * @return list<int>
     */
    private static function from(Project $project, int $workSite, int $reportSite): array
    {
        $general = self::general($project);

        return match (true) {
            $workSite !== $general => [$workSite, $general],
            $reportSite !== $general => [$reportSite, $general],
            default => [$general, ...array_diff($project->sites->modelKeys(), [$general])],
        };
    }

    /**
     * What the reports say that wait for the manager, as long as what they are about may still be counted here.
     *
     * @param  Collection<int, ScheduleTask>  $tasks  each with its line
     * @return array<int, list<array{BigDecimal, list<int>}>> by line of the estimate: a volume, and where its concrete may have been written down
     */
    public static function told(Project $project, Collection $tasks): array
    {
        [$sites, $told] = [$tasks->mapWithKeys(fn (ScheduleTask $task) => [$task->estimate_line_id => $task->line->site_id])->all(), []];
        foreach ($sites === [] ? [] : Progress::sentIn($project->id, array_keys($sites), today()->subDays(self::DAYS)->format('Y-m-d')) as $row) {
            $told[$row->estimate_line_id][] = [decimal($row->volume), self::from($project, $sites[$row->estimate_line_id], $row->site_id)];
        }

        return $told;
    }

    /** @return array<string, array<int, array<string, BigDecimal>>> what the approved reports have used up of what lay on the site, by heap, building and day */
    private static function taken(Project $project, array $heaps, string $since): array
    {
        $rows = Supply::only(DB::table('stock_movements')->where(aside('project_id'), $project->id), 'stock_movements', array_map(strval(...), array_keys($heaps)))->where('kind', 'use')->where('from_place', 'site')->where('happened_on', '>=', $since)
            ->whereNotExists(fn (Builder $query) => $query->from('stock_movements as back')->whereColumn('back.reverses_id', 'stock_movements.id'))->get(['estimate_line_id', 'extra_material_id', 'site_id', 'for_site_id', 'happened_on', 'quantity']);
        $taken = [];
        foreach ($rows as $row) {
            [$heap, $site, $day] = [$heaps[Supply::ref($row)], $row->for_site_id ?? $row->site_id, substr($row->happened_on, 0, 10)];
            $taken[$heap][$site][$day] = decimal($row->quantity)->plus($taken[$heap][$site][$day] ?? 0);
        }

        return $taken;
    }

    /** One report after the other. What was poured on its own day comes first, and then what is still open from the days before. */
    private function count(object $report): void
    {
        $rest = $report->quantity;
        foreach ($report->sites as $site) {
            foreach ([true, false] as $isSameDay) {
                foreach ($this->days[$report->heap][$site] ?? [] as $day => $poured) {
                    if ($isSameDay ? $day === $report->day : $poured->isOpen && $day < $report->day) {
                        $some = BigDecimal::min($rest, $poured->left);
                        [$rest, $poured->left] = [$rest->minus($some), $poured->left->minus($some)];
                    }
                }
            }
        }
    }

    /** @return array<string, array<int, true>> the days with a report that nobody has approved yet, and the buildings whose concrete it may still count */
    private static function waiting(Project $project, string $since): array
    {
        [$sites, $general, $found] = [$project->sites->modelKeys(), self::general($project), []];
        foreach (DB::table('daily_reports')->where('project_id', $project->id)->where('status', '!=', 'approved')->where('work_date', '>=', $since)->get(['site_id', 'work_date']) as $report) {
            foreach ($report->site_id === $general ? $sites : [$report->site_id, (int) $general] as $site) {
                $found[substr($report->work_date, 0, 10)][$site] = true;
            }
        }

        return $found;
    }

    /**
     * @param  callable(): array  $waiting  see waiting(). Only asked if it matters
     * @return array<string, array<int, BigDecimal>> what no report has counted, by heap and building
     */
    private function left(callable $waiting): array
    {
        [$found, $days] = [[], null];
        foreach ($this->days as $heap => $sites) {
            foreach ($sites as $site => $all) {
                foreach ($all as $day => $poured) {
                    if (! $poured->isOpen || ! $poured->left->isPositive()) {
                        continue;
                    }
                    // More is poured than the plan says. Once all the reports of the day have counted most of it, nobody will count the last fifth.
                    if ($poured->left->multipliedBy(5)->isGreaterThan($poured->all) || isset(($days ??= $waiting())[$day][$site])) {
                        $found[$heap][$site] = $poured->left->plus($found[$heap][$site] ?? 0);
                    }
                }
            }
        }

        return $found;
    }
}
