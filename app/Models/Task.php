<?php

namespace App\Models;

use App\Models\Concerns\QuickRows;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** What one person has to do by a certain day. */
class Task extends Model
{
    use QuickRows;

    public const STATUSES = [
        'new' => 'Yeni', 'working' => 'İcrada', 'done' => 'Yerinə yetirilib', 'cancelled' => 'Ləğv edilib',
        // Counted from the day and never stored.
        'late' => 'Vaxtı keçib',
    ];

    public const OPEN = ['new', 'working'];

    protected $fillable = ['project_id', 'site_id', 'title', 'comment', 'assignee_id', 'due_on', 'user_id', 'form_key'];

    protected $attributes = ['status' => 'new'];

    protected function casts(): array
    {
        return ['due_on' => 'date', 'done_at' => 'datetime', 'site_id' => 'integer', 'assignee_id' => 'integer'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assignee_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $query->whereIn('project_id', $user->visibleProjects()->select('projects.id'));
    }

    /** In a closed project nothing is waited for any more. */
    public function scopeOpen(Builder $query): void
    {
        $query->whereIn('status', self::OPEN)->whereHas('project', fn (Builder $query) => $query->where('status', '!=', 'closed'));
    }

    public function scopeLate(Builder $query): void
    {
        $query->open()->whereDate('due_on', '<', today());
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }

    public function state(): string
    {
        return $this->isOpen() && $this->day('due_on') < today()->format('Y-m-d') ? 'late' : $this->status;
    }

    public function isDoneInTime(): bool
    {
        return $this->status === 'done' && $this->day('done_at') <= $this->day('due_on');
    }

    /** The one who has to do it says how it goes, and so does whoever gives out tasks. */
    public function canBeMovedBy(User $user): bool
    {
        return $user->editsTasks() || $this->assignee_id === $user->id;
    }
}
