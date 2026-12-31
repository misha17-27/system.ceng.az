<?php

namespace App\Models;

use App\Support\Schedule\Workdays;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** What somebody has earned: by a report, by hand, by a stage or by a month. It never changes: what was wrong is cancelled with a reason and written anew. */
class Accrual extends Model
{
    public const STATUSES = ['waiting' => 'Təsdiq gözləyir', 'confirmed' => 'Təsdiqlənib', 'refused' => 'Rədd edilib', 'withdrawn' => 'Geri götürülüb', 'cancelled' => 'Ləğv edilib'];

    /** It takes some of the accepted work, or may still do so. */
    public const LIVE = ['waiting', 'confirmed'];

    /** Its sum before anybody has written the price. */
    public const UNPRICED = 'məlum deyil';

    protected $fillable = ['project_id', 'deal_id', 'report_id', 'stage_id', 'from_on', 'to_on', 'quantity', 'month_days', 'posted_on', 'price', 'amount', 'status', 'note', 'user_id', 'form_key'];

    protected function casts(): array
    {
        return [
            'from_on' => 'date', 'to_on' => 'date', 'posted_on' => 'date', 'quantity' => 'decimal:4', 'price' => 'decimal:4', 'amount' => 'decimal:2', 'month_days' => 'integer',
            'decided_at' => 'datetime', 'cancelled_at' => 'datetime',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function deal(): BelongsTo
    {
        return $this->belongsTo(Deal::class);
    }

    /** The daily report that says who did the work. */
    public function report(): BelongsTo
    {
        return $this->belongsTo(DailyReport::class, 'report_id');
    }

    public function stage(): BelongsTo
    {
        return $this->belongsTo(DealStage::class, 'stage_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /** How it is divided between lines of the estimate and buildings today. */
    public function shares(): HasMany
    {
        return $this->hasMany(AccrualShare::class)->whereNull('replaced_at')->orderBy('id');
    }

    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $query->whereIn('accruals.project_id', $user->visibleProjects()->select('projects.id'));
    }

    public function scopeLive(Builder $query): void
    {
        $query->whereIn('accruals.status', self::LIVE);
    }

    public function isLive(): bool
    {
        return in_array($this->status, self::LIVE, true);
    }

    /** Of a salary: nobody else has a month with so many days in it. */
    public function isMonth(): bool
    {
        return $this->month_days !== null;
    }

    /** Whoever wrote it does not confirm it as well, except the director. */
    public function canBeDecidedBy(User $user): bool
    {
        return $user->approvesReports() && ($user->isDirector() || $this->user_id !== $user->id);
    }

    public function title(): string
    {
        return "Hesablama № {$this->id}";
    }

    /** What it is for: "Dekabr 2026", "Mərhələ: Qapı", "18.12.2026". */
    public function about(): string
    {
        return match (true) {
            $this->isMonth() => self::monthName($this->from_on->month, $this->from_on->year),
            $this->stage_id !== null => "Mərhələ: {$this->stage->name}",
            $this->from_on->equalTo($this->to_on) => $this->to_on->format('d.m.Y'),
            default => ScheduleTask::days($this->from_on, $this->to_on),
        };
    }

    /** How much of the work it is, for a list that says no sums. It follows the name of the work: "100 m²", "mərhələ: Qapı", "bütün iş". */
    public function what(): string
    {
        return match (true) {
            $this->stage_id !== null => lcfirst($this->about()),
            $this->isMonth() => $this->about(),
            $this->quantity !== null => qty($this->quantity).' '.($this->deal->unit ?? 'gün'),
            default => 'bütün iş',
        };
    }

    /** "Dekabr 2026" */
    public static function monthName(int $month, int $year): string
    {
        return Workdays::MONTHS[$month]." {$year}";
    }
}
