<?php

namespace App\Support\Summary;

use App\Models\Customer;
use App\Models\Performer;
use App\Models\Project;
use App\Models\ScheduleTask;
use App\Models\Site;
use App\Models\Supplier;
use App\Models\User;
use App\Support\Role;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What a person has chosen for a report. All of it stands in the address, so it goes along to the next report, into Excel and onto the paper, where words() says it.
 * A report only takes what it can use, and only of that anything is shown.
 */
class Choice
{
    /** The names in the address. */
    public const KEYS = ['dovr', 'bas', 'son', 'gun', 'layihe', 'bina', 'q', 'mesul', 'nov', 'usta', 'yazan', 'movqe', 'movqesiz', 'kim', 'ad', 'sifarisci'];

    /** @var array<string, string> what stands in the address */
    private readonly array $typed;

    /** @var Collection<int, Project> all that this person sees, those that are handed over or closed, too */
    public readonly Collection $projects;

    public readonly ?Project $project;

    public readonly ?Site $site;

    /** The first and the last day. Null: from the beginning, or until today. */
    public readonly ?string $from;

    public readonly ?string $until;

    /** The day of a report that is about one day, never one that is still to come. */
    public readonly string $day;

    /** @param array<string, string> $days what was typed as "bas", "son" and "gun" and is a real day, see Controller::checkPeriod(): the days go far, into names of files and into queries */
    public function __construct(Request $request, public readonly User $user, private readonly array $days)
    {
        $this->typed = array_filter(array_map(fn (mixed $value) => is_string($value) ? trim(mb_substr($value, 0, 100)) : '', array_intersect_key($request->query(), array_flip(self::KEYS))), fn (string $value) => $value !== '');
        $this->projects = $user->visibleProjects()->with(['sites', 'estimates'])->orderBy('code')->get()->keyBy('id')->toBase();
        // Somebody else's project does not exist, and neither does a building of another one.
        $this->project = $this->has('layihe') ? $this->projects->get((int) $this->word('layihe')) ?? abort(404) : ($this->projects->count() === 1 ? $this->projects->first() : null);
        $this->site = $this->project && $this->has('bina') ? $this->project->sites->firstWhere('code', $this->word('bina')) : null;
        [$this->from, $this->until] = $this->period();
        $this->day = min($days['gun'] ?? today()->format('Y-m-d'), today()->format('Y-m-d'));
    }

    public function has(string $key): bool
    {
        return isset($this->typed[$key]);
    }

    public function word(string $key): string
    {
        return $this->typed[$key] ?? '';
    }

    /** Until the tenth of a month people settle the one before it. After that they look at this one. @return array{?string, ?string} */
    private function period(): array
    {
        if ($this->word('dovr') === 'butun') {
            return [null, null];
        }
        if ($this->has('bas') || $this->has('son')) {
            // No paper is written for a day that is still to come, and what is owed on such a day nobody knows.
            return [$this->days['bas'] ?? null, isset($this->days['son']) ? min($this->days['son'], today()->format('Y-m-d')) : null];
        }

        return self::month(today()->day <= 10 ? -1 : 0);
    }

    /** @return array{string, string} the first and the last day of a month, of this one until today */
    public static function month(int $back): array
    {
        $first = today()->startOfMonth()->addMonthsNoOverflow($back);

        return [$first->format('Y-m-d'), min(today(), $first->copy()->endOfMonth())->format('Y-m-d')];
    }

    /** @return list<int> the project that was chosen, or all of them */
    public function projectIds(): array
    {
        return $this->project ? [$this->project->id] : $this->projects->keys()->all();
    }

    /** For a link: the same choice with something else in it. @param array<string, string|int|null> $changes null takes it out */
    public function with(array $changes = []): array
    {
        return array_filter([...$this->typed, ...array_map(fn (string|int|null $value) => $value === null ? null : (string) $value, $changes)], fn (?string $value) => $value !== null && $value !== '');
    }

    /**
     * What stands on top of the paper.
     *
     * @param  list<string>  $keys  what this report has used
     * @return list<string>
     */
    public function words(array $keys): array
    {
        $day = fn (string $day) => Carbon::parse($day)->format('d.m.Y');
        $said = [
            'dovr' => match (true) {
                $this->from === null && $this->until === null => 'Bütün dövr',
                $this->from === null => "Başlanğıcdan {$day($this->until)} tarixinədək",
                default => ScheduleTask::days($this->from, $this->until ?? today()),
            },
            'layihe' => $this->project?->title() ?? 'Bütün layihələr',
            'bina' => $this->site ? "Bina: {$this->site->code} {$this->site->name}" : null,
            'q' => $this->has('q') ? "Mövqe: {$this->word('q')}" : null,
            'mesul' => ($person = $this->person('mesul')) ? "Məsul şəxs: {$person->full_name}" : null,
            'yazan' => ($person = $this->person('yazan')) ? "Yazan: {$person->full_name}" : null,
            'usta' => ($one = $this->performer()) ? "Usta və ya texnikanın sahibi: {$one->name}" : null,
            // CostsReport says it itself: only it knows how the kinds are called.
            'nov' => null,
            'movqesiz' => $this->has('movqesiz') ? 'Yalnız mövqesiz xərclər'.(($whose = CostsReport::LOOSE[$this->word('movqesiz')] ?? null) ? ': '.($whose === 'other' ? 'digər' : PlanFact::BELOW[$whose]) : '') : null,
            'kim' => $this->whom()?->name, 'ad' => $this->has('ad') ? "Ad: {$this->word('ad')}" : null,
            'gun' => "{$day($this->day)} tarixinə",
            'sifarisci' => ($one = $this->customer()) ? "Sifarişçi: {$one->name}" : null,
        ];

        return array_values(array_filter(array_replace(array_flip($keys), array_intersect_key($said, array_flip($keys)))));
    }

    /** Whom one can choose from. @return array<int, string> names by id */
    public function options(string $key): array
    {
        $ids = $this->projectIds();
        $of = fn (string $model, callable $where) => $model::where(fn (Builder $query) => $where($query))->orderBy($model === User::class ? 'full_name' : 'name')->pluck($model === User::class ? 'full_name' : 'name', 'id')->all();

        return match ($key) {
            'mesul' => $of(User::class, fn (Builder $query) => $query->whereIn('id', DB::table('schedule_tasks')->whereNull('removed_in')->whereIntegerInRaw('project_id', $ids)->select('responsible_id'))),
            'yazan' => $of(User::class, fn (Builder $query) => self::ofProjects($query, $ids)),
            'usta' => $this->user->seesWages() ? $of(Performer::class, fn (Builder $query) => $query->whereIn('id', DB::table('deals')->whereIntegerInRaw('project_id', $ids)->select('performer_id'))) : [],
            'sifarisci' => $of(Customer::class, fn (Builder $query) => $query->whereIntegerInRaw('id', $this->projects->pluck('customer_id')->unique())),
        };
    }

    /** Somebody who works in one of the projects that this person sees. */
    public function person(string $key): ?User
    {
        return $this->has($key) ? User::whereKey((int) $this->word($key))->where(fn (Builder $query) => self::ofProjects($query, $this->projects->keys()->all()))->first() : null;
    }

    /** The team, and a director: he writes in every project and belongs to no team. */
    private static function ofProjects(Builder $query, array $ids): Builder
    {
        return $query->whereHas('memberProjects', fn (Builder $projects) => $projects->whereIntegerInRaw('projects.id', $ids))->orWhereHas('roles', fn (Builder $roles) => $roles->where('role', Role::Director->value));
    }

    public function performer(): ?Performer
    {
        // Without this right nobody finds out what one of them has earned, whatever is typed into the address.
        return $this->has('usta') && $this->user->seesWages() ? Performer::whereKey((int) $this->word('usta'))->whereExists(fn ($query) => $query->from('deals')->whereColumn('performer_id', 'performers.id')->whereIntegerInRaw('project_id', $this->projects->keys()))->first() : null;
    }

    public function customer(): ?Customer
    {
        return $this->has('sifarisci') ? Customer::whereKey((int) $this->word('sifarisci'))->whereIntegerInRaw('id', $this->projects->pluck('customer_id')->unique())->first() : null;
    }

    /** Whose account it is: "t5" is a supplier, "u7" a master or the owner of a machine. */
    public function whom(): Supplier|Performer|null
    {
        [$what, $id] = [substr($this->word('kim'), 0, 1), (int) substr($this->word('kim'), 1)];

        return match (true) {
            $what === 't' && $this->user->seesCash() => Supplier::find($id),
            $what === 'u' && $this->user->seesWages() => Performer::whereKey($id)->whereExists(fn ($query) => $query->from('deals')->whereColumn('performer_id', 'performers.id')->whereIntegerInRaw('project_id', $this->projects->keys()))->first(),
            default => null,
        };
    }
}
