<?php

namespace App\Support\Labour;

use App\Models\Accrual;
use App\Models\Attendance as Mark;
use App\Models\DailyReport;
use App\Models\DayOff;
use App\Models\Deal;
use App\Models\Performer;
use App\Models\Project;
use App\Models\User;
use App\Support\Role;
use App\Support\Text;
use Brick\Math\BigDecimal;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Who was there on a day. Until somebody saves the day nobody knows, and that is no absence. Whoever only rents out a machine is not asked about: his terms are about the machine, see Deal::scopeOfPeople(). */
class Attendance
{
    /** Said to whoever has marked a day while a colleague was doing the same. */
    public const CHANGED = 'Siz qeyd edərkən bu günün siyahısı dəyişib. Fərqli sətirlərin yanında indi nə yazıldığı göstərilir: yoxlayın və yenidən yadda saxlayın.';

    /** The other project has no name here: whoever marks the day may not see it. */
    private const ELSEWHERE = 'Bu gün başqa layihədə qeyd olunub. Burada da yazmaq olmaz. Burada işləyibsə, layihə rəhbəri o biri layihədəki qeydi dəyişməlidir.';

    public function __construct(private readonly Performers $performers) {}

    /**
     * Everybody whose terms have this day among them.
     * rest: why nobody is expected on this day, null on a working day; count: how many people have come, null as long as nobody has saved the day; version: a mark of what the page showed;
     * rows: by master, in the order of their names. terms: what he works on that day; mark: what was saved, with share, people, by; off: his leave or illness; elsewhere: so much of the day other projects have marked, null if none;
     * counts: a number of people is asked, not a share; closed: why the mark does not change any more; accrual: the pay in this project that closes it; suggested: what is chosen before anybody has said anything, null if nothing is.
     *
     * @param  bool  $isAll  everybody has come on a day on which nobody was expected
     * @return object{rest: ?string, count: ?int, version: string, rows: Collection<int, object{performer: Performer, terms: Collection<int, Deal>, mark: ?object, off: ?DayOff, elsewhere: ?BigDecimal, counts: bool, closed: ?string, accrual: ?int, suggested: ?string}>}
     */
    public static function sheet(Project $project, Carbon $day, bool $isAll = false): object
    {
        [$date, $next] = [$day->format('Y-m-d'), day_after($day->format('Y-m-d'))];
        $terms = Deal::ofPeople()->with([...Deal::NAMED, 'performer.crew'])->where('project_id', $project->id)->inForce($date)->orderBy('id')->get()->groupBy('performer_id')->toBase();
        $people = $terms->keys()->all();
        [$here, $elsewhere] = [[], []];
        foreach (DB::table('attendances')->join('users', 'users.id', '=', 'attendances.user_id')->whereIntegerInRaw('performer_id', $people)->where('work_date', '>=', $date)->where('work_date', '<', $next)->get(['attendances.*', 'users.full_name as by']) as $mark) {
            if ($mark->project_id === $project->id) {
                $here[$mark->performer_id] = $mark;
            } elseif (($share = decimal($mark->share))->isPositive()) {
                // Whoever was not there may well be here.
                $elsewhere[$mark->performer_id] = $share->plus($elsewhere[$mark->performer_id] ?? 0);
            }
        }
        $off = DayOff::within($date, $date)->whereNull('person_id')->where(fn ($whose) => $whose->whereNull('performer_id')->orWhereIntegerInRaw('performer_id', $people))->orderBy('id')->get();
        [$holiday, $rest] = [$off->firstWhere('performer_id', null), null];
        if ($holiday !== null || $day->isSunday()) {
            $rest = $holiday === null ? 'Bazar günüdür.' : 'Bayramdır'.($holiday->name === null ? '.' : ": {$holiday->name}.");
        }
        $off = $off->whereNotNull('performer_id')->keyBy('performer_id');
        [$paid, $last] = [self::paid($project, $people, $date, $off->keys()->all()), self::last($project, $people, $date)];
        $rows = $terms->map(function (Collection $terms, int $id) use ($here, $elsewhere, $off, $rest, $paid, $last, $project, $isAll) {
            [$performer, $mark] = [$terms[0]->performer, $here[$id] ?? null];
            $month = isset($paid[$id]) ? $paid[$id]->firstWhere('project_id', $project->id) ?? $paid[$id][0] : null;
            $isHere = $mark?->accrual_id !== null || $month?->project_id === $project->id;
            $row = (object) [
                'performer' => $performer, 'terms' => $terms, 'mark' => $mark, 'off' => $off->get($id), 'elsewhere' => $elsewhere[$id] ?? null, 'accrual' => $isHere ? $mark?->accrual_id ?? $month->id : null, 'suggested' => null,
                // A card may have become that of a crew since. What was saved stays what it was.
                'counts' => $mark === null ? ! $performer->isPerson() : $mark->people !== null,
                'closed' => match (true) {
                    $isHere => 'Bu günün haqqı hesablanıb, qeyd dəyişmir.',
                    $month !== null => 'Bu gün üçün başqa layihədə maaşı təsdiqlənib, qeyd dəyişmir.',
                    default => null,
                },
            ];
            if (($rest === null || $isAll) && $row->off === null && $row->elsewhere === null && $row->closed === null) {
                $row->suggested = $row->counts ? (isset($last[$id]) ? (string) $last[$id] : null) : '1';
            }

            return $row;
        })->sortBy(fn (object $row) => Text::fold($row->performer->name));

        return (object) ['rest' => $rest, 'rows' => $rows, 'count' => $here === [] ? null : self::sum($here), 'version' => self::version($rows)];
    }

    /** What closes the day: a salary that was confirmed for it. In other projects as well, or he would be paid for it twice; by the calendar nobody looks at the marks, so there it does not, and neither does a day that was marked there: it was paid by its mark, and nobody marks more than one day a day. @param list<int> $off those who have leave on this day: that was paid there whatever was marked @return Collection<int, Collection<int, object>> by master */
    private static function paid(Project $project, array $people, string $day, array $off): Collection
    {
        return DB::table('accruals')->join('deals', 'deals.id', '=', 'accruals.deal_id')->whereIntegerInRaw('deals.performer_id', $people)->whereNotNull('accruals.month_days')->whereIn('accruals.status', Accrual::LIVE)
            ->where('accruals.from_on', '<', day_after($day))->where('accruals.to_on', '>=', $day)->where(fn (Builder $where) => $where->where('accruals.project_id', $project->id)->orWhere(fn (Builder $other) => $other->where('deals.month_rule', 'workdays')
                ->where(fn (Builder $whole) => $whole->whereIntegerInRaw('deals.performer_id', $off)->orWhereNotExists(fn (Builder $mark) => $mark->selectRaw('1')->from('attendances')->whereColumn('attendances.performer_id', 'deals.performer_id')->whereColumn('attendances.project_id', 'accruals.project_id')
                    ->where('attendances.work_date', '>=', $day)->where('attendances.work_date', '<', day_after($day))))))
            ->orderBy('accruals.id')->get(['accruals.id', 'accruals.project_id', 'deals.performer_id'])->groupBy('performer_id');
    }

    /** How many people of a crew came the last time that anybody of it did. @return array<int, int> by master */
    private static function last(Project $project, array $people, string $day): array
    {
        $days = DB::table('attendances')->where('project_id', $project->id)->whereIntegerInRaw('performer_id', $people)->where('work_date', '<', $day)->where('people', '>', 0)->groupBy('performer_id')->select('performer_id', DB::raw('max(work_date) as last_day'));

        return DB::table('attendances')->joinSub($days, 'latest', fn ($join) => $join->on('latest.performer_id', '=', 'attendances.performer_id')->on('latest.last_day', '=', 'attendances.work_date'))
            ->where('project_id', $project->id)->pluck('people', 'attendances.performer_id')->all();
    }

    /** @param iterable<object> $marks */
    private static function sum(iterable $marks): int
    {
        $count = 0;
        foreach ($marks as $mark) {
            $count += decimal($mark->share)->isPositive() ? $mark->people ?? 1 : 0;
        }

        return $count;
    }

    /** How many people came that day. Null as long as nobody has saved it. */
    public static function present(int $projectId, Carbon $day): ?int
    {
        $marks = DB::table('attendances')->where('project_id', $projectId)->where('work_date', '>=', $day->format('Y-m-d'))->where('work_date', '<', day_after($day->format('Y-m-d')))->get(['share', 'people']);

        return $marks->isEmpty() ? null : self::sum($marks);
    }

    /**
     * The same beside the daily reports of the day, for whoever is writing one of them. A correction speaks of the people of the report it corrects, so only one of the two counts.
     *
     * @return object{came: ?int, written: int, left: ?int, isKept: bool} how many came, how many of them other reports speak of, how many are left for this one, and whether anything is said about it at all
     */
    public static function reported(int $projectId, Carbon $day, ?DailyReport $except = null): object
    {
        $came = self::present($projectId, $day);
        $written = (int) DailyReport::current()->where('project_id', $projectId)->where('work_date', '>=', $day->format('Y-m-d'))->where('work_date', '<', day_after($day->format('Y-m-d')))
            ->where(fn ($counts) => $counts->whereNull('corrects_id')->orWhere('status', 'approved'))->whereKeyNot(array_filter([$except?->id, $except?->corrects_id]))->sum('workers');

        return (object) ['came' => $came, 'written' => $written, 'left' => $came === null ? null : max(0, $came - $written), 'isKept' => self::isKept($projectId, $day, $came)];
    }

    /** Whether a daily report says anything about who came that day: where nobody works on terms there is no attendance either. @param ?int $came see present() */
    public static function isKept(int $projectId, Carbon $day, ?int $came): bool
    {
        return $came !== null || Deal::ofPeople()->where('project_id', $projectId)->inForce($day->format('Y-m-d'))->exists();
    }

    /** @param Collection<int, object> $rows see sheet() */
    private static function version(Collection $rows): string
    {
        return seen($rows->map(fn (object $row) => [$row->performer->id, $row->counts, $row->mark === null ? null : [(string) decimal($row->mark->share), $row->mark->people], (string) $row->elsewhere, $row->closed, $row->off?->id])->values());
    }

    /**
     * The whole day at once, and with it somebody who is not on the list yet: he gets terms that nobody has filled in, from this day on.
     *
     * @param  array{shares: array<int, ?string>, people: array<int, ?string>}  $answers  by master: how much of the day somebody was there ("1", "0.5", "0"), and how many of a crew. Null takes the mark back, and whoever is missing here stays as he is
     * @param  ?array{name: string, phone: ?string, kind: string, same: ?string, people: ?int, form_key: string}  $new
     * @param  string  $version  see sheet()
     * @return ?Performer who came new; it says by wasRecentlyCreated whether his card is new as well
     */
    public function save(Project $project, User $user, Carbon $day, array $answers, ?array $new, string $version): ?Performer
    {
        $key = $new === null ? null : Labour::key([...$new, 'day' => $day->format('Y-m-d')]);

        return Labour::change($project, function () use ($project, $user, $day, $answers, $new, $version, $key) {
            $gate = $new === null || Deal::where('form_key', $key)->exists() ? null : $this->arrive($project, $user, $day, $new, $key);
            // He may be marked in another project at this moment, or his month confirmed: that one waits here.
            Salary::hold(Deal::ofPeople()->where('project_id', $project->id)->inForce($day->format('Y-m-d'))->distinct()->pluck('performer_id')->all());
            $sheet = self::sheet($project, $day);
            $own = $gate === null ? null : $sheet->rows->pull($gate->performer_id);
            [$write, $drop, $said, $wrong] = [[], [], [], []];
            foreach ($sheet->rows as $id => $row) {
                $typed = $answers[$row->counts ? 'people' : 'shares'];
                if (! array_key_exists($id, $typed) || $typed[$id] === self::answer($row)) {
                    continue;
                }
                if ($problem = self::problem($row, $typed[$id])) {
                    $wrong[($row->counts ? 'people' : 'rows').".{$id}"] = $problem.($problem === self::ELSEWHERE ? ' Hələlik burada “Qeyd etmə” seçin.' : '');
                } elseif ($typed[$id] === null) {
                    $drop[] = $row->mark->id;
                } else {
                    $write[$id] = [$row->counts, $typed[$id]];
                }
                $said[] = "{$row->performer->name}: ".self::said($row, self::answer($row)).' → '.self::said($row, $typed[$id]);
            }
            if ($own !== null) {
                $answer = $own->counts ? (string) $new['people'] : '1';
                if ($problem = self::problem($own, $answer)) {
                    $wrong['name'] = "{$own->performer->name}: ".lcfirst($problem);
                }
                $write[$own->performer->id] = [$own->counts, $answer];
            }
            // Pressed twice all of it is written already, and then no colleague is to blame.
            if (($said !== [] || $own !== null || self::isLost($answers, $sheet->rows)) && self::version($sheet->rows) !== $version) {
                $wrong = ['project' => self::CHANGED, ...$wrong];
            }
            if ($wrong) {
                throw ValidationException::withMessages($wrong);
            }
            if ($write || $drop) {
                $this->write($project, $user, $day, $write, $drop);
                $count = self::present($project->id, $day);
                journal($sheet->count === null || $said === [] ? "Davamiyyət yazıldı, {$day->format('d.m.Y')}: ".($count ?? 0).' nəfər gəlib' : "Davamiyyət dəyişdirildi, {$day->format('d.m.Y')}: ".Text::some($said, 10), $project);
            }

            return $gate?->performer;
        });
    }

    /** Something was answered about somebody who is not on the list any more, or of whom something else is asked now: a crew has become one person. @param Collection<int, object> $rows see sheet() */
    private static function isLost(array $answers, Collection $rows): bool
    {
        foreach (['shares' => false, 'people' => true] as $kind => $counts) {
            foreach ($answers[$kind] as $id => $answer) {
                if ($answer !== null && ($rows[$id] ?? null)?->counts !== $counts) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Somebody at the gate. The project manager says later how he is paid. */
    private function arrive(Project $project, User $user, Carbon $day, array $new, string $key): Deal
    {
        // The key of the form belongs to these terms: whoever writes the next man in it means another card.
        $performer = $this->performers->take($user, Arr::except($new, 'form_key'));
        if ($performer->isPerson() && $new['kind'] !== 'person') {
            // The number of the man who leads a crew is often known as his own.
            throw ValidationException::withMessages(blank($new['same']) ? ['phone' => "Bu telefon siyahıda bir ustanındır: {$performer->name}. ".($new['kind'] === 'crew' ? 'Briqadanı' : 'Podratçını').' telefonsuz və ya başqa nömrə ilə yazın. Usta tək gəlibsə, “Kimdir?” xanasında “Usta” seçin.']
                : ['same' => "{$performer->name} bir nəfərdir. ".($new['kind'] === 'crew' ? 'Briqadadırsa' : 'Podratçıdırsa').', “Xeyr, başqa adamdır” seçin. Usta tək gəlibsə, “Kimdir?” xanasında “Usta” seçin.']);
        }
        $deals = Deal::ofPeople()->where('project_id', $project->id)->where('performer_id', $performer->id);
        if ((clone $deals)->inForce($day->format('Y-m-d'))->exists()) {
            throw ValidationException::withMessages(['name' => "{$performer->name} bu siyahıda artıq var. Onu yuxarıda qeyd edin, burada isə adını, telefonunu və sayı silin."]);
        }
        $problem = match (true) {
            $performer->isPerson() && ($new['people'] ?? 1) !== 1 => "{$performer->name} bir nəfərdir. Briqadadırsa, “Kimdir?” xanasında “Briqada” seçin.",
            ! $performer->isPerson() && $new['people'] === null => "{$performer->name}: neçə nəfər gəlib? Yazın.",
            default => null,
        };
        if ($problem) {
            throw ValidationException::withMessages(['came' => $problem]);
        }
        // He was written down on a later day, and now it turns out that he had come before.
        $next = $deals->where('starts_on', '>=', day_after($day->format('Y-m-d')))->where(fn ($last) => $last->whereNull('ends_on')->orWhereColumn('ends_on', '>=', 'starts_on'))->orderBy('starts_on')->first();
        $deal = $next?->isUnknown() ? $next : new Deal(['project_id' => $project->id, 'performer_id' => $performer->id, 'user_id' => $user->id, 'responsible_id' => $user->hasRole(Role::Foreman) ? $user->id : null, 'ends_on' => $next?->starts_on->copy()->subDay()]);
        $deal->fill(['starts_on' => $day, 'form_key' => $key])->save();
        journal("Ərazidə yazıldı: {$performer->name}, {$day->format('d.m.Y')} tarixindən", $project);

        return $deal->setRelation('performer', $performer);
    }

    /** What was saved, as the form says it; null without a mark. */
    public static function answer(object $row): ?string
    {
        return match (true) {
            $row->mark === null => null,
            $row->counts => (string) $row->mark->people,
            default => (string) decimal($row->mark->share)->strippedOfTrailingZeros(),
        };
    }

    /** The same in words: "Gəlib", "6 nəfər", "qeyd yoxdur". */
    public static function said(object $row, ?string $answer): string
    {
        return match (true) {
            $answer === null => 'qeyd yoxdur',
            $row->counts => "{$answer} nəfər",
            default => Mark::SHARES[$answer],
        };
    }

    private static function problem(object $row, ?string $answer): ?string
    {
        if ($row->closed !== null) {
            return $row->closed;
        }
        // Of a crew some may be here and some there. A man is not there for more than one day a day.
        if ($row->counts || $answer === null || $row->elsewhere === null || $row->elsewhere->plus($answer)->isLessThanOrEqualTo(1)) {
            return null;
        }

        return $row->elsewhere->isLessThan(1) ? 'Bu gün başqa layihədə yarım gün qeyd olunub. Burada ən çox “Yarım gün” yazmaq olar.' : self::ELSEWHERE;
    }

    /**
     * @param  array<int, array{bool, string}>  $write  by master: whether it is a number of people, and what was answered
     * @param  list<int>  $drop  marks that somebody has taken back
     */
    private function write(Project $project, User $user, Carbon $day, array $write, array $drop): void
    {
        $rows = [];
        foreach ($write as $id => [$counts, $answer]) {
            $rows[] = [
                'project_id' => $project->id, 'performer_id' => $id, 'work_date' => "{$day->format('Y-m-d')} 00:00:00", 'share' => $counts ? (string) min(1, (int) $answer) : $answer, 'people' => $counts ? (int) $answer : null,
                'user_id' => $user->id, 'created_at' => now(), 'updated_at' => now(),
            ];
        }
        DB::table('attendances')->upsert($rows, ['project_id', 'performer_id', 'work_date'], ['share', 'people', 'user_id', 'updated_at']);
        DB::table('attendances')->whereIntegerInRaw('id', $drop)->delete();
    }
}
