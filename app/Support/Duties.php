<?php

namespace App\Support;

use App\Models\DailyReport;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** From whom and for which days a daily report is expected: every working day from a foreman who has a project in progress. */
class Duties
{
    /** Monday to Saturday, see the open questions in docs/TZ.md. */
    public static function isWorkday(CarbonInterface $day): bool
    {
        return ! $day->isSunday();
    }

    /** "Yesterday" for the list of missing reports: on Monday it is Saturday. */
    public static function lastWorkday(): string
    {
        $day = today()->subDay();

        return (self::isWorkday($day) ? $day : $day->subDay())->format('Y-m-d');
    }

    /** Called after every change of roles, teams, accounts and project statuses. What was expected on the days before stays as it was. */
    public static function sync(): void
    {
        $now = User::where('is_active', true)->whereHas('roles', fn (Builder $query) => $query->where('role', Role::Foreman->value))
            ->whereHas('memberProjects', fn (Builder $query) => $query->where('status', 'active'))->pluck('id');
        $known = DB::table('report_duties')->whereNull('ends_on')->pluck('user_id', 'id');
        $over = $known->diff($now)->keys();
        DB::table('report_duties')->whereIn('id', $over)->where('starts_on', '>=', today()->format('Y-m-d'))->delete();
        DB::table('report_duties')->whereIn('id', $over)->update(['ends_on' => today()->subDay()->format('Y-m-d')]);
        DB::table('report_duties')->insert($now->diff($known)->map(fn (int $id) => ['user_id' => $id, 'starts_on' => today()->format('Y-m-d')])->values()->all());
    }

    /**
     * Today is not over yet, so nothing is expected of it so far.
     *
     * @return array<int, list<string>> days by person
     */
    public static function days(string $from, string $to): array
    {
        $to = min($to, today()->subDay()->format('Y-m-d'));
        $days = [];
        foreach (DB::table('report_duties')->where('starts_on', '<=', $to)->where(fn ($query) => $query->whereNull('ends_on')->orWhere('ends_on', '>=', $from))->get() as $duty) {
            $last = min($to, substr($duty->ends_on ?? $to, 0, 10));
            for ($day = Carbon::parse(max($from, substr($duty->starts_on, 0, 10))); $day->format('Y-m-d') <= $last; $day->addDay()) {
                if (self::isWorkday($day)) {
                    $days[$duty->user_id][$day->format('Y-m-d')] = true;
                }
            }
        }

        return array_map(fn (array $set) => array_keys($set), $days);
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
        foreach (DailyReport::where('status', '!=', 'draft')->where($own)->whereDate('work_date', '>=', $from)->whereDate('work_date', '<=', $to)->toBase()->get(['user_id', 'work_date']) as $row) {
            $days[$row->user_id][substr($row->work_date, 0, 10)] = true;
        }

        return array_map(fn (array $set) => array_keys($set), $days);
    }
}
