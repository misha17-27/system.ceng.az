<?php

namespace App\Models;

use App\Support\Notices;
use App\Support\Role;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class Project extends Model
{
    /** What the card offers. To hand a building over, to close its project and to take either back are actions of their own, see App\Support\Projects. */
    public const STAGES = ['preparing' => 'Hazırlıq', 'active' => 'İcrada'];

    public const STATUSES = [...self::STAGES, 'handed' => 'Təhvil verilib', 'closed' => 'Bağlanıb'];

    /** Until there is a contract the card belongs to the tenders, and no other page shows it, see User::visibleProjects(). */
    public const TENDERS = ['tender' => 'Tender', 'lost' => 'Tender arxivi'];

    public const CLOSED = 'Layihə bağlanıb. Məlumatlara yalnız baxmaq olar.';

    /** Two actions have waited for each other, and the database has broken this one off. */
    public const BUSY = 'Eyni anda başqa əməkdaş da yazırdı, ona görə heç nə saxlanılmadı. Yenidən basın.';

    // The code is given once by the system and is never editable. The day of the handover has a page of its own.
    protected $fillable = ['name', 'customer_id', 'address', 'status', 'starts_on', 'ends_on', 'form_key'];

    protected $attributes = ['status' => 'preparing'];

    /** One operation may be made of several, see exclusively(). */
    private static int $depth = 0;

    /** Whether the warnings may depend on one of them. */
    private static bool $warns = false;

    /** Whether what is left to do about the masters may depend on one of them. */
    private static bool $isLabour = false;

    protected function casts(): array
    {
        return ['starts_on' => 'date', 'ends_on' => 'date', 'handed_on' => 'date', 'closed_on' => 'date', 'cabinet' => 'array', 'cost_told' => 'decimal:2'];
    }

    protected static function booted(): void
    {
        static::creating(function (Project $project) {
            $last = Project::query()->orderByDesc('id')->value('code');
            $project->code = sprintf('L-%03d', $last ? (int) substr($last, 2) + 1 : 1);
        });
        static::created(fn (Project $project) => $project->sites()->create(['code' => Site::GENERAL, 'name' => 'Ümumi (bütün layihə üçün)']));
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class);
    }

    /** What the customer has to agree to before it is bought. */
    public function approvalRules(): HasMany
    {
        return $this->hasMany(ApprovalRule::class)->orderBy('id');
    }

    /**
     * @param  string  $right  "may_approve": they answer about materials; "may_agree": about another price and another last day of the contract
     * @return Collection<int, User> those of the customer who may answer for it in this project
     */
    public function representatives(string $right = 'may_approve'): Collection
    {
        return $this->members()->with('roles')->wherePivot($right, true)->where('is_active', true)->orderBy('full_name')->get()->filter(fn (User $person) => $person->isOutsider())->values();
    }

    public function sites(): HasMany
    {
        return $this->hasMany(Site::class)->orderBy('code');
    }

    /** The building that general material is for, if there is no choice. Null: there are several, and somebody has to say which one it is. */
    public function onlySite(): ?Site
    {
        $buildings = $this->loadMissing('sites')->sites->reject(fn (Site $site) => $site->isGeneral());

        return $buildings->count() > 1 ? null : $buildings->first() ?? $this->sites->first();
    }

    /** Whether several buildings need this material, so that it has to be known which part is whose. */
    public function shares(EstimateLine|ExtraMaterial $item): bool
    {
        return $item->site->isGeneral() && $this->onlySite() === null;
    }

    public function estimates(): HasMany
    {
        return $this->hasMany(Estimate::class)->orderBy('id');
    }

    public function tender(): HasOne
    {
        return $this->hasOne(Tender::class)->chaperone();
    }

    /** Every version of every drawing and specification. */
    public function drawings(): HasMany
    {
        return $this->hasMany(Drawing::class)->orderBy('id');
    }

    /** The newest version first. */
    public function offers(): HasMany
    {
        return $this->hasMany(Offer::class)->orderByDesc('version')->chaperone();
    }

    /** Whoever shows its sum or its last day shows what the approved changes have made of them, see Contract::sum(). */
    public function contract(): HasOne
    {
        return $this->hasOne(Contract::class)->with('approvedChanges')->chaperone();
    }

    /** What was agreed with masters, crews and contractors here. */
    public function deals(): HasMany
    {
        return $this->hasMany(Deal::class)->orderBy('id');
    }

    /**
     * The volumes, the lines and the sale prices of its estimates belong to what was signed. From then on only an approved request changes them, see App\Support\Change\Changes.
     * Where the contract was there before the first estimate, nobody has agreed on any line: such files are taken until a change of a line has been approved. One that only gives more days says nothing about the lines.
     */
    public function hasAgreedEstimates(): bool
    {
        if ($this->contract === null || $this->contract->estimate_amount !== null) {
            return $this->contract !== null;
        }
        $changes = $this->contract->approvedChanges->modelKeys();

        return $changes !== [] && ChangeLine::whereIntegerInRaw('change_id', $changes)->exists();
    }

    /** Documents for the customer. They stay closed until the manager opens them. */
    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable')->orderByDesc('id');
    }

    /**
     * Those who have to act on something in this project. Where nobody in the team has the role, the directors answer for it.
     *
     * @param  Role|list<Role>  $role  several: whoever has one of them can do it
     * @return Collection<int, User>
     */
    public function inCharge(Role|array $role, ?int $exceptUser = null): Collection
    {
        $with = fn (array $roles) => fn (Builder $query) => $query->whereIn('role', array_column($roles, 'value'));
        $people = $this->members()->where('is_active', true)->whereHas('roles', $with(is_array($role) ? $role : [$role]))->whereKeyNot($exceptUser)->get();

        return $people->isNotEmpty() ? $people : User::where('is_active', true)->whereHas('roles', $with([Role::Director]))->whereKeyNot($exceptUser)->get();
    }

    /** Whether nobody here may do what only this role does. The directors are told of it, see inCharge(), but unless one of them has this role as well they cannot do it either: somebody has to be added. */
    public function lacks(Role $role): bool
    {
        $has = fn (Role $one) => fn (Builder $query) => $query->where('role', $one->value);

        return $this->members()->where('is_active', true)->whereHas('roles', $has($role))->doesntExist()
            && User::where('is_active', true)->whereHas('roles', $has(Role::Director))->whereHas('roles', $has($role))->doesntExist();
    }

    /**
     * The other way round: the projects where inCharge() names this person.
     *
     * @param  ?string  $exceptUser  the column with the one who does not count, in the query around this one
     */
    public function scopeWhereInCharge(Builder $query, User $user, Role $role, ?string $exceptUser = null): void
    {
        $people = fn (Builder $members) => $members->where('is_active', true)->whereHas('roles', fn (Builder $query) => $query->where('role', $role->value))
            ->when($exceptUser, fn (Builder $members) => $members->whereColumn('users.id', '!=', $exceptUser));

        $query->where(fn (Builder $query) => $query->whereHas('members', fn (Builder $members) => $people($members)->whereKey($user->id))
            ->when($user->isDirector(), fn (Builder $query) => $query->orWhereDoesntHave('members', $people)));
    }

    /** Whether somebody in the team does this work. Here no director stands in for them, see inCharge(). */
    public function hasPerson(Role $role): bool
    {
        return $this->loadMissing('members.roles')->members->contains(fn (User $person) => $person->is_active && $person->hasRole($role));
    }

    /** Whether the customer may see this part of the project, see Cabinet::SECTIONS. Nothing is open until somebody opens it. */
    public function opens(string $section): bool
    {
        return in_array($section, $this->cabinet ?? [], true);
    }

    /** Whom the customer calls: the manager of the contract, and if there is none, or he does not work here any more, a manager of the team. */
    public function contact(): ?User
    {
        $manager = $this->contract?->manager;

        return $manager?->is_active ? $manager : $this->members()->where('is_active', true)->whereHas('roles', fn (Builder $query) => $query->where('role', Role::Manager->value))->orderBy('users.id')->first();
    }

    public function isClosed(): bool
    {
        return $this->status === 'closed';
    }

    /** Its works still matter: it is not handed over and not closed. */
    public function isGoingOn(): bool
    {
        return ! in_array($this->status, ['handed', 'closed'], true);
    }

    public function isTender(): bool
    {
        return isset(self::TENDERS[$this->status]);
    }

    /** A tender that is still in work: its estimates and offers can be changed. */
    public function isUndecided(): bool
    {
        return $this->isTender() && $this->tender->outcome === null;
    }

    /** Estimates and drawings can still be loaded: it is not closed and, as a tender, not decided. */
    public function isInWork(): bool
    {
        return $this->isTender() ? $this->isUndecided() : ! $this->isClosed();
    }

    /** There is a contract that may still change. Until it is signed the estimate itself is put right, and nobody has to agree to that. */
    public function takesChanges(): bool
    {
        return ! $this->isClosed() && $this->contract !== null;
    }

    /** The page of the card at its present stage. */
    public function url(): string
    {
        return route($this->isTender() ? 'tenders.show' : 'projects.show', $this->id);
    }

    /**
     * Posts a document: all of it or nothing. Two people working on one project wait for each other,
     * so a balance cannot be spent twice. The first step is a write that changes nothing: it takes
     * the lock in PostgreSQL and also in SQLite, which has no "select for update".
     * Whatever has been done, the warnings of the project are true at the end of it.
     *
     * @param  bool  $warns  false for drafts, tasks, prices, photos and papers: no warning follows from them, and in a big project it takes longer to count the warnings than to do the work.
     *                       What only sometimes matters is false as well, and says so once it does, see mustWarn()
     */
    public function exclusively(callable $work, bool $warns = true): mixed
    {
        return all_or_nothing(function () use ($work, $warns) {
            $row = DB::table('projects')->where('id', $this->id);
            $row->update(['status' => DB::raw('status')]);
            $now = $row->first(['status', 'reminded_on']);
            if ($now?->status === 'closed') {
                throw ValidationException::withMessages(['project' => self::CLOSED]);
            }
            // Without a day they have never been counted, or the team has changed since then.
            self::$warns = $warns || $now?->reminded_on === null || self::$depth > 0 && self::$warns;
            self::$isLabour = self::$depth > 0 && self::$isLabour;
            self::$depth++;
            try {
                $result = $work();
            } finally {
                self::$depth--;
            }
            if (self::$depth === 0 && (self::$warns || self::$isLabour)) {
                $isNewDay = substr((string) $now?->reminded_on, 0, 10) !== today()->format('Y-m-d');
                $count = self::$warns ? fn () => Notices::warnings($this->fresh(), withLabour: self::$isLabour || $isNewDay) : fn () => Notices::labour($this->fresh());
                // A warning that could not be written must not undo what the person has done. The next action counts them again.
                rescue(fn () => DB::transaction($count), fn () => DB::table('projects')->where('id', $this->id)->update(['reminded_on' => null]));
            }

            return $result;
        });
    }

    /**
     * What has just been done inside exclusively() may change the warnings of the project after all.
     *
     * @param  ?int  $ofProject  where only the money is locked, as in the draft of an invoice: whatever happens in this project next counts them again.
     *                           It is told so after the end, because whoever has locked the project may be waiting for the money
     */
    public static function mustWarn(?int $ofProject = null): void
    {
        self::$warns = true;
        if (self::$depth === 0 && $ofProject !== null) {
            DB::afterCommit(fn () => DB::table('projects')->where('id', $ofProject)->update(['reminded_on' => null]));
        }
    }

    /** What has just been done inside exclusively() may change what is left to do about the masters, see Undone. Nothing else asks for that to be counted again. */
    public static function labourChanged(): void
    {
        self::$isLabour = true;
    }

    public function title(): string
    {
        return "{$this->code} {$this->name}";
    }
}
