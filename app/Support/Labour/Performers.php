<?php

namespace App\Support\Labour;

use App\Models\Deal;
use App\Models\MoneyOperation;
use App\Models\Performer;
use App\Models\User;
use App\Support\Text;
use App\Support\Words;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** The cards of masters, crews and contractors. Nobody opens them by hand: whoever writes the terms or somebody at the gate gets a card along with them. */
class Performers
{
    /**
     * Who this may be among those that are there: the phone says it for sure, the name only makes one ask.
     *
     * @return object{same: ?Performer, alike: Collection<int, Performer>}
     */
    public static function find(string $name, ?string $phone, ?int $except = null): object
    {
        $others = fn () => Performer::whereKeyNot($except)->orderBy('id');
        $same = ($digits = Performer::digits($phone)) ? $others()->withPhone($digits)->first() : null;
        [$alike, $words] = [$others(), Text::words($name)];
        foreach ($words as $word) {
            $alike->whereRaw(...Words::in('name', $word));
        }

        return (object) ['same' => $same, 'alike' => $same !== null || $words === [] ? collect() : $alike->get()->filter(fn (Performer $performer) => Text::plain($performer->name) === Text::plain($name))->values()->toBase()];
    }

    /**
     * Two men may have one name, and whoever reads a list has to know which of them is meant: beside such a name stands his phone, or what he does if nobody knows his phone.
     *
     * @param  iterable<Performer>  $performers  all of the list
     * @return array<int, string> the names by the card
     */
    public static function apart(iterable $performers): array
    {
        $names = collect($performers)->keyBy('id');
        $same = $names->countBy(fn (Performer $performer) => Text::plain($performer->name));

        return $names->map(fn (Performer $performer) => $same[Text::plain($performer->name)] === 1 ? $performer->name
            : "{$performer->name}, ".($performer->phone ?? implode(', ', array_filter([Text::lower(Performer::KINDS[$performer->kind]), $performer->speciality]))))->all();
    }

    /**
     * Somebody out of the list, or a new one, inside the operation that needs him. The page can tell by wasRecentlyCreated which of the two it was.
     *
     * @param  array{performer_id?: ?int, kind?: ?string, name?: ?string, phone?: ?string, same?: ?string, form_key?: ?string}  $whom  same: the answer to "Bu həmin adamdır?", his number or "other"
     */
    public function take(User $user, array $whom): Performer
    {
        if ($id = $whom['performer_id'] ?? null) {
            // Until the end of the operation nobody throws his card away.
            return Performer::lockForUpdate()->find($id) ?? throw ValidationException::withMessages(['performer_id' => 'Bu adam artıq siyahıda yoxdur. Yenidən seçin.']);
        }
        self::alone();
        $known = self::find($whom['name'], $whom['phone'] ?? null);
        if ($known->same !== null) {
            return $known->same;
        }
        if ($known->alike->isNotEmpty() && ($whom['same'] ?? null) !== 'other') {
            $chosen = $known->alike->firstWhere('id', (int) ($whom['same'] ?? 0)) ?? throw ValidationException::withMessages(['same' => 'Siyahıda bu adla artıq var. Həmin adamdırsa, “Bəli” seçin, başqadırsa, “Xeyr”.']);
            // Now it is known how to reach him.
            if (blank($chosen->phone) && filled($whom['phone'] ?? null)) {
                $chosen->update(['phone' => $whom['phone']]);
            }

            return $chosen;
        }

        return $this->create($user, $whom);
    }

    /** @param array{kind?: ?string, name: string, phone?: ?string, speciality?: ?string, crew_id?: ?int, note?: ?string, form_key?: ?string} $data */
    public function create(User $user, array $data): Performer
    {
        return all_or_nothing(function () use ($user, $data) {
            if ($known = isset($data['form_key']) ? Performer::firstWhere('form_key', $data['form_key']) : null) {
                return $known;
            }
            $performer = Performer::create([...Arr::only($data, (new Performer)->getFillable()), 'kind' => $data['kind'] ?? 'person', 'name' => Text::clean($data['name']), 'user_id' => $user->id]);
            journal('Siyahıya yazıldı: '.$performer->said());

            return $performer;
        });
    }

    /**
     * @param  array{kind: string, name: string, phone: ?string, speciality: ?string, crew_id: ?int, note: ?string}  $data
     * @param  callable(array): void  $unchanged  refuses if someone else has saved this card in the meantime, unless it says already what is about to be written
     */
    public function update(Performer $performer, array $data, callable $unchanged): void
    {
        $data = [...$data, 'name' => Text::clean($data['name']), 'crew_id' => $data['kind'] === 'person' ? $data['crew_id'] : null];
        $this->hold($performer, function () use ($performer, $data, $unchanged) {
            $unchanged($data);
            $other = self::find('', $data['phone'], $performer->id)->same;
            if ($other !== null) {
                throw ValidationException::withMessages(['phone' => "Bu telefon siyahıda başqasınındır: {$other->name}. Nömrəni yoxlayın."]);
            }
            if ($data['kind'] !== $performer->kind && $performer->isPerson() && $performer->deals()->where('kind', 'month')->exists()) {
                throw ValidationException::withMessages(['kind' => 'Onun aylıq maaşı var, aylıq maaş isə yalnız usta üçündür.']);
            }
            if ($data['kind'] !== 'crew' && $performer->people()->exists()) {
                throw ValidationException::withMessages(['kind' => 'Bu briqadada adamlar var. Əvvəlcə onların kartında briqadanı dəyişin.']);
            }
            $former = $performer->name;
            $performer->update($data);
            if ($performer->wasChanged()) {
                journal("Kart dəyişdirildi: {$performer->name}".($former === $performer->name ? '' : ". Əvvəl: {$former}"));
            }
            if ($performer->wasChanged('name')) {
                // The notifications about the masters name him.
                Labour::recount(Deal::where('performer_id', $performer->id)->distinct()->pluck('project_id'));
            }
        });
    }

    /** A card that was opened by mistake. Whoever has terms somewhere, or money, stays: papers name him. */
    public function drop(Performer $performer): void
    {
        $this->hold($performer, function () use ($performer) {
            $why = Deal::where('performer_id', $performer->id)->exists() ? 'Onunla razılaşma var, ona görə kart silinmir.' : self::kept($performer);
            if ($why !== null) {
                throw ValidationException::withMessages(['project' => $why]);
            }
            $performer->people()->update(['crew_id' => null]);
            DB::table('days_off')->where('performer_id', $performer->id)->delete();
            $performer->delete();
            journal("Kart silindi: {$performer->name}");
        });
    }

    /** How somebody comes into the list, for whoever reads that there is nobody. */
    public static function begin(User $user): string
    {
        return $user->editsTerms() ? 'Layihədə “Razılaşma yaz” və ya “Texnika gəldi” düyməsini basın.' : 'Razılaşmanı layihə rəhbəri yazır.';
    }

    /** Why the card of somebody without terms stays all the same; null if it can go. */
    public static function kept(Performer $performer): ?string
    {
        return MoneyOperation::where('performer_id', $performer->id)->exists() ? 'Ona ödəniş yazılıb. Geri alınsa da, kassada adı qalır, ona görə kart silinmir.' : null;
    }

    /**
     * Two projects may write down the same new man at one moment: the second one waits here and finds his card. The list belongs to no project and may be empty, so there is no row to lock.
     * SQLite lets only one person write at a time anyway.
     */
    private static function alone(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('lock table performers in share row exclusive mode');
        }
    }

    /** The card as it is now, until the end of the operation. */
    private function hold(Performer $performer, callable $work): void
    {
        all_or_nothing(function () use ($performer, $work) {
            self::alone();
            if (DB::table('performers')->where('id', $performer->id)->update(['name' => DB::raw('name')])) {
                $performer->refresh();
                $work();
            }
        });
    }
}
