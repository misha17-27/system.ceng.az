<?php

namespace App\Models;

use App\Support\Role;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/** What was done in one building on one day. An approved report never changes: a correction is a new one. */
class DailyReport extends Model
{
    public const STATUSES = ['draft' => 'Qaralama', 'sent' => 'Göndərilib', 'approved' => 'Təsdiqlənib', 'returned' => 'Geri qaytarılıb'];

    /** Its author can still change it. */
    public const OPEN = ['draft', 'returned'];

    public const WEATHER = ['clear' => 'Günəşli', 'cloudy' => 'Buludlu', 'rain' => 'Yağışlı', 'snow' => 'Qarlı', 'wind' => 'Küləkli'];

    public const PHOTOS = 20;

    /** Signs in what is written beside it for the customer. */
    public const NOTE = 1000;

    protected $fillable = ['project_id', 'site_id', 'user_id', 'work_date', 'weather', 'workers', 'idle_reason', 'lost_hours', 'plan_tomorrow', 'corrects_id', 'correction_reason', 'visible_to_customer', 'customer_note', 'form_key'];

    protected $attributes = ['status' => 'draft'];

    protected function casts(): array
    {
        return ['work_date' => 'date', 'lost_hours' => 'decimal:2', 'sent_at' => 'datetime', 'first_sent_at' => 'datetime', 'approved_at' => 'datetime', 'visible_to_customer' => 'boolean'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function works(): HasMany
    {
        return $this->hasMany(ReportWork::class, 'report_id')->orderBy('id');
    }

    public function materials(): HasMany
    {
        return $this->hasMany(ReportMaterial::class, 'report_id')->orderBy('id');
    }

    /** Who did the works of the day, as far as somebody is paid for them by volume. */
    public function labours(): HasMany
    {
        return $this->hasMany(ReportLabour::class, 'report_id')->orderBy('id');
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable')->orderBy('id');
    }

    /** The approved report that this one corrects. */
    public function corrects(): BelongsTo
    {
        return $this->belongsTo(DailyReport::class, 'corrects_id');
    }

    /** At any stage. Only one of them is ever approved. */
    public function corrections(): HasMany
    {
        return $this->hasMany(DailyReport::class, 'corrects_id')->orderBy('id');
    }

    /** A draft is nobody else's business until it is sent. */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $query->whereIn('project_id', $user->visibleProjects()->select('projects.id'))
            ->where(fn (Builder $query) => $query->where('status', '!=', 'draft')->orWhere('user_id', $user->id));
    }

    /** Not replaced by an approved correction. */
    public function scopeCurrent(Builder $query): void
    {
        $query->whereDoesntHave('corrections', fn (Builder $query) => $query->where('status', 'approved'));
    }

    /** What the customer may read: opened by hand, approved, and not replaced by a correction. */
    public function scopeForCustomer(Builder $query, Project $project): void
    {
        $query->where('project_id', $project->id)->where('status', 'approved')->where('visible_to_customer', true)->current();
    }

    public function isReplaced(): bool
    {
        return $this->corrections->contains('status', 'approved');
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }

    /** Nobody approves a report of their own, except the director. */
    public function canBeApprovedBy(User $user): bool
    {
        return $user->approvesReports() && ($user->isDirector() || $this->user_id !== $user->id);
    }

    public function canBeCorrectedBy(User $user): bool
    {
        return $this->status === 'approved' && $user->writesReports() && ($this->user_id === $user->id || $user->hasRole(Role::Director, Role::Manager));
    }

    public function title(): string
    {
        return "Hesabat {$this->work_date->format('d.m.Y')}, {$this->site->code}";
    }
}
