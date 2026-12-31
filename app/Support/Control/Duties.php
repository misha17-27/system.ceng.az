<?php

namespace App\Support\Control;

use App\Models\DailyReport;
use App\Models\User;
use App\Support\Notices;
use App\Support\Role;
use App\Support\Schedule\Workdays;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/** From whom and for which days a daily report is expected: every working day from a foreman who has a project in progress. */
class Duties
{
    /** "Yesterday" for the list of missing reports: on Monday it is Saturday. */
    public static function lastWorkday(): string
    {
        return Workdays::day(Workdays::number(today()->subDay()))->format('Y-m-d');
    }

    /** @return Builder<User> who writes reports today */
    private static function people(): Builder
    {
        return User::where('is_active', true)->whereHas('roles', fn (Builder $query) => $query->where('role', Role::Foreman->value))
            ->whereHas('memberProjects', fn (Builder $query) => $query->where('status', 'active'));
    }

    /** Called after every change of roles, teams, accounts and project statuses. What was expected on the days before stays as it was. */
    public static function sync(): void
    {
        $now = self::people()->pluck('id');
        $known = DB::table('report_duties')->whereNull('ends_on')->pluck('user_id', 'id');
        $over = $known->diff($now)->keys();
        DB::table('report_duties')->whereIn('id', $over)->where('starts_on', '>=', today()->format('Y-m-d'))->delete();
        DB::table('report_duties')->whereIn('id', $over)->update(['ends_on' => today()->subDay()->format('Y-m-d')]);
        DB::table('report_duties')->insert($now->diff($known)->map(fn (int $id) => ['user_id' => $id, 'starts_on' => today()->format('Y-m-d')])->values()->all());
        Notices::reports();
    }

    /**
     * Up to today. Whether a report can still come in time says until().
     *
     * @return array<int, array<string, true>> by person and day
     */
    public static function days(string $from, string $to): array
    {
        $to = min($to, today()->format('Y-m-d'));
        $days = $named = [];
        foreach (DB::table('report_duties')->where('starts_on', '<=', $to)->where(fn ($query) => $query->whereNull('ends_on')->orWhere('ends_on', '>=', $from))->get() as $duty) {
            $last = Workdays::number(min($to, substr($duty->ends_on ?? $to, 0, 10)));
            for ($day = Workdays::from(max($from, substr($duty->starts_on, 0, 10))); $day <= $last; $day++) {
                $days[$duty->user_id][$named[$day] ??= Workdays::day($day)->format('Y-m-d')] = true;
            }
        }

        return $days;
    }

    /**
     * Who of these had to write about that day, has not and still writes reports.
     *
     * @param  list<int>  $people
     * @return Collection<int, User> with their projects in progress
     */
    public static function missing(string $day, array $people): Collection
    {
        $owing = array_diff(array_intersect($people, array_keys(self::days($day, $day))), array_keys(self::handedIn($day, $day)));

        return self::people()->with(['memberProjects' => fn ($query) => $query->where('status', 'active')->orderBy('projects.id')])->findMany($owing);
    }

    /**
     * Reports about that day which these people have begun and not sent, each in a project that is still in progress.
     *
     * @param  Collection<int, User>  $people  see missing()
     * @return array<int, DailyReport> by person, the one that was begun last
     */
    public static function drafts(string $day, Collection $people): array
    {
        $drafts = $people->isEmpty() ? collect() : DailyReport::where('status', 'draft')->whereNull('corrects_id')->whereIntegerInRaw('user_id', $people->modelKeys())->where('work_date', '>=', $day)->where('work_date', '<', day_after($day))->orderBy('id')->get(['id', 'user_id', 'project_id']);

        return $drafts->filter(fn (DailyReport $draft) => $people->find($draft->user_id)->memberProjects->contains($draft->project_id))->keyBy('user_id')->all();
    }

    /** A report comes in time until this day is over: the next one on which work is done. */
    public static function until(string $day): string
    {
        return Workdays::day(Workdays::number($day) + 1)->format('Y-m-d');
    }

    /**
     * One report a day is enough, whatever became of it later. Correcting a report of somebody else is not writing one's own.
     *
     * @return array<int, list<string>> days for which a report was handed in, by person
     */
    public static function handedIn(string $from, string $to): array
    {
        $days = [];
        $own = fn (Builder $query) => $query->whereNull('corrects_id')->orWhereExists(fn ($query) => $query->from('daily_reports as first')->whereColumn('first.id', 'daily_reports.corrects_id')->whereColumn('first.user_id', 'daily_reports.user_id'));
        foreach (DailyReport::where('status', '!=', 'draft')->where($own)->where('work_date', '>=', $from)->where('work_date', '<', day_after($to))->toBase()->get(['user_id', 'work_date']) as $row) {
            $days[$row->user_id][substr($row->work_date, 0, 10)] = true;
        }

        return array_map(fn (array $set) => array_keys($set), $days);
    }
}
