<?php

namespace App\Support\Labour;

use App\Models\DayOff;
use App\Models\Performer;
use App\Models\User;
use App\Support\Control\Control;
use App\Support\Notices;
use App\Support\Text;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Holidays, leave and illness as people write them down. What follows from them is counted where it is needed: in Salary, in Attendance and in Duties. */
class DaysOff
{
    /** The masters are one list for the whole company, but the leave of the staff is only for those who lead them. */
    public static function visibleTo(User $user): Builder
    {
        return DayOff::with(['performer', 'person', 'user'])->when(! $user->isDirector(), fn (Builder $query) => $query->where(fn (Builder $query) => $query->whereNull('person_id')->orWhereIn('person_id', Control::people($user)->reorder()->select('users.id'))));
    }

    /**
     * Who may have leave or be ill. A crew has none of its own, and whoever had left before the former month began is paid for no month any more.
     *
     * @return array<string, array<string, string>> two lists of names, those of the staff by "u5" and those of the masters by "p5"
     */
    public static function whom(User $user): array
    {
        $since = today()->startOfMonth()->subMonth()->format('Y-m-d');
        $masters = Performer::where('kind', 'person')->whereHas('deals', fn (Builder $query) => $query->ofPeople()->where(fn (Builder $query) => $query->whereNull('ends_on')->orWhere('ends_on', '>=', $since)))->get(['id', 'kind', 'name', 'phone', 'speciality']);

        $names = Performers::apart($masters);

        return array_filter([
            'Əməkdaşlar' => Control::people($user)->setEagerLoads([])->where('is_active', true)->get()->mapWithKeys(fn (User $person) => ["u{$person->id}" => $person->full_name])->all(),
            'Ustalar' => $masters->sortBy(fn (Performer $performer) => Text::fold($performer->name))->mapWithKeys(fn (Performer $performer) => ["p{$performer->id}" => $names[$performer->id].($performer->speciality === null || str_ends_with($names[$performer->id], ", {$performer->speciality}") ? '' : ", {$performer->speciality}")])->all(),
        ]);
    }

    /** @param array{kind: string, whose: ?string, starts_on: string, ends_on: string, name: ?string, form_key: string} $data whose: as in whom(), null for the whole company */
    public function create(User $user, array $data): DayOff
    {
        $id = $data['whose'] === null ? null : (int) substr($data['whose'], 1);
        $whose = ['performer_id' => $id !== null && $data['whose'][0] === 'p' ? $id : null, 'person_id' => $id !== null && $data['whose'][0] === 'u' ? $id : null];

        return all_or_nothing(function () use ($user, $data, $whose) {
            self::alone($whose['performer_id']);
            if ($known = DayOff::firstWhere('form_key', $key = Labour::key($data))) {
                return $known;
            }
            $same = DayOff::where('kind', $data['kind'])->where($whose)->where('starts_on', '<', day_after($data['starts_on']))->where('ends_on', '>=', $data['ends_on'])->first();
            if ($same !== null) {
                throw ValidationException::withMessages(['starts_on' => "Bu günlər artıq yazılıb: {$same->said()}, {$same->period()}."]);
            }
            $off = DayOff::create([...Arr::only($data, ['kind', 'starts_on', 'ends_on', 'name']), ...$whose, 'user_id' => $user->id, 'form_key' => $key]);
            journal("İstirahət günü yazıldı: {$off->said()}, {$off->period()}");
            self::told($off);

            return $off;
        });
    }

    /** The second of two people waits here and then finds what the first has written: there is no row that both of them would lock. */
    private static function alone(?int $performerId): void
    {
        $isSqlite = DB::getDriverName() === 'sqlite';
        if ($isSqlite) {
            // There only one can write at a time, and whoever has read before he writes is turned away.
            DB::table('days_off')->where('id', 0)->update(['kind' => DB::raw('kind')]);
        }
        // Until this is written nobody throws the card of the master away.
        if ($performerId !== null && ! Performer::lockForUpdate()->find($performerId)) {
            throw ValidationException::withMessages(['whose' => 'Siyahıdan seçin.']);
        }
        if (! $isSqlite) {
            DB::statement('lock table days_off in share row exclusive mode');
        }
    }

    /** On a day off nobody owes a report, and what comes after it is in time until later. The masters write none. */
    private static function told(DayOff $off): void
    {
        if ($off->performer_id === null) {
            Notices::reports($off->person_id);
        }
    }

    /** Salaries that have been confirmed stay as they are. */
    public function drop(DayOff $off): void
    {
        all_or_nothing(function () use ($off) {
            if (DayOff::whereKey($off->id)->delete()) {
                journal("İstirahət günü silindi: {$off->said()}, {$off->period()}");
                self::told($off);
            }
        });
    }
}
