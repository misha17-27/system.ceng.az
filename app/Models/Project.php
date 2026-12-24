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
    public const STATUSES = ['preparing' => 'Hazırlıq', 'active' => 'İcrada', 'handed' => 'Təhvil verilib', 'closed' => 'Bağlanıb'];

    /** Until there is a contract the card belongs to the tenders, and no other page shows it, see User::visibleProjects(). */
    public const TENDERS = ['tender' => 'Tender', 'lost' => 'Tender arxivi'];

    public const CLOSED = 'Layihə bağlanıb. Məlumatlara yalnız baxmaq olar.';

    // The code is given once by the system and is never editable.
    protected $fillable = ['name', 'customer_id', 'address', 'status', 'starts_on', 'ends_on'];

    protected $attributes = ['status' => 'preparing'];

    /** One operation may be made of several, see exclusively(). */
    private static int $depth = 0;

    protected function casts(): array
    {
        return ['starts_on' => 'date', 'ends_on' => 'date'];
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

    public function sites(): HasMany
    {
        return $this->hasMany(Site::class)->orderBy('code');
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

    public function contract(): HasOne
    {
        return $this->hasOne(Contract::class)->chaperone();
    }

    /** Documents for the customer. They stay closed until the manager opens them. */
    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable')->orderByDesc('id');
    }

    /**
     * Those who have to act on something in this project. Where nobody in the team has the role, the directors answer for it.
     *
     * @return Collection<int, User>
     */
    public function inCharge(Role $role, ?int $exceptUser = null): Collection
    {
        $with = fn (Role $role) => fn (Builder $query) => $query->where('role', $role->value);
        $people = $this->members()->where('is_active', true)->whereHas('roles', $with($role))->whereKeyNot($exceptUser)->get();

        return $people->isNotEmpty() ? $people : User::where('is_active', true)->whereHas('roles', $with(Role::Director))->whereKeyNot($exceptUser)->get();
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
     */
    public function exclusively(callable $work): mixed
    {
        return DB::transaction(function () use ($work) {
            $row = DB::table('projects')->where('id', $this->id);
            $row->update(['status' => DB::raw('status')]);
            if ($row->value('status') === 'closed') {
                throw ValidationException::withMessages(['project' => self::CLOSED]);
            }
            self::$depth++;
            try {
                $result = $work();
            } finally {
                self::$depth--;
            }
            if (self::$depth === 0) {
                // A warning that could not be written must not undo what the person has done.
                rescue(fn () => DB::transaction(fn () => Notices::warnings($this->fresh())));
            }

            return $result;
        }, 3);
    }

    public function title(): string
    {
        return "{$this->code} {$this->name}";
    }
}
