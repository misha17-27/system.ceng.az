<?php

namespace App\Models;

use App\Support\Role;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MaterialRequest extends Model
{
    public const STATUSES = ['draft' => 'Qaralama', 'sent' => 'Göndərilib', 'partial' => 'Qismən təmin olunub', 'done' => 'Yerinə yetirilib', 'cancelled' => 'Ləğv edilib'];

    public const OPEN = ['sent', 'partial'];

    protected $fillable = ['project_id', 'number', 'user_id', 'status', 'sent_at'];

    protected function casts(): array
    {
        return ['sent_at' => 'datetime'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(MaterialRequestLine::class, 'request_id')->orderBy('id');
    }

    /** A draft belongs to its author alone until it is sent. */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $query->whereIn('project_id', $user->visibleProjects()->select('projects.id'))
            ->where(fn (Builder $query) => $query->where('status', '!=', 'draft')->orWhere('user_id', $user->id));
    }

    public function canBeCancelledBy(User $user): bool
    {
        return $user->editsRequests() && ($this->user_id === $user->id || $user->hasRole(Role::Director, Role::Manager, Role::Buyer));
    }

    public function title(): string
    {
        return self::called($this->number);
    }

    public static function called(int $number): string
    {
        return "Material sifarişi № {$number}";
    }
}
