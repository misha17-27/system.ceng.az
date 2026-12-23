<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class Project extends Model
{
    public const STATUSES = ['preparing' => 'Hazırlıq', 'active' => 'İcrada', 'handed' => 'Təhvil verilib', 'closed' => 'Bağlanıb'];

    public const CLOSED = 'Layihə bağlanıb. Məlumatlara yalnız baxmaq olar.';

    // The code is given once by the system and is never editable.
    protected $fillable = ['name', 'customer_id', 'address', 'status', 'starts_on', 'ends_on'];

    protected $attributes = ['status' => 'preparing'];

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

    public function isClosed(): bool
    {
        return $this->status === 'closed';
    }

    /**
     * Posts a document: all of it or nothing. Two people working on one project wait for each other,
     * so a balance cannot be spent twice. The first step is a write that changes nothing: it takes
     * the lock in PostgreSQL and also in SQLite, which has no "select for update".
     */
    public function exclusively(callable $work): mixed
    {
        return DB::transaction(function () use ($work) {
            $row = DB::table('projects')->where('id', $this->id);
            $row->update(['status' => DB::raw('status')]);
            if ($row->value('status') === 'closed') {
                throw ValidationException::withMessages(['project' => self::CLOSED]);
            }

            return $work();
        }, 3);
    }

    public function title(): string
    {
        return "{$this->code} {$this->name}";
    }
}
