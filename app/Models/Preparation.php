<?php

namespace App\Models;

use App\Support\Money\Debts;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/** One thing that has to be ready before the work on the site begins. */
class Preparation extends Model
{
    public const AREAS = ['site' => 'Ərazi', 'utilities' => 'Kommunikasiya', 'supply' => 'Təchizat', 'crew' => 'Heyət və texnika', 'start' => 'İşə hazırlıq'];

    /** Where each of them stands on the page. */
    public const PARTS = ['site' => 'erazi', 'utilities' => 'kommunikasiya', 'supply' => 'techizat', 'crew' => 'heyet', 'start' => 'ise-hazirliq'];

    /** What usually shows that it is done. */
    public const PROOFS = ['site' => 'baxış qeydi və foto', 'utilities' => 'qoşulma qeydi', 'supply' => 'təhvil sənədi', 'crew' => 'təyinat siyahısı', 'start' => 'məsul şəxsin təsdiqi'];

    public const STATUSES = [
        'new' => 'Başlanmayıb', 'working' => 'İcrada', 'done' => 'Hazırdır', 'skipped' => 'Lazım deyil',
        // Counted from the day and never stored.
        'late' => 'Vaxtı keçib',
    ];

    public const OPEN = ['new', 'working'];

    protected $fillable = ['project_id', 'area', 'title', 'resource', 'cost', 'responsible_id', 'planned_on', 'user_id', 'form_key'];

    protected $attributes = ['status' => 'new'];

    protected function casts(): array
    {
        return ['cost' => 'decimal:2', 'planned_on' => 'date', 'done_on' => 'date', 'responsible_id' => 'integer'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function responsible(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsible_id');
    }

    /** Whoever has said that it is ready. */
    public function finisher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'done_by');
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable')->orderBy('id');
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
        $query->open()->whereDate('planned_on', '<', today());
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }

    public function state(): string
    {
        return $this->isOpen() && $this->planned_on->isBefore(today()) ? 'late' : $this->status;
    }

    /** How many days it is late, or was late when it became ready. */
    public function daysLate(): int
    {
        $until = $this->status === 'done' ? $this->done_on : today();

        return $this->status === 'skipped' ? 0 : max(0, (int) $this->planned_on->diffInDays($until));
    }

    /** @param iterable<self> $works those whose cost nobody knows yet are left out */
    public static function costOf(iterable $works): BigDecimal
    {
        return Debts::sum(collect($works)->whereNotNull('cost')->pluck('cost'));
    }

    /** In one line, without the cost: "Ərazi: hasar çəkmək. Əli Həsənov, 10.01.2027". */
    public function said(): string
    {
        return self::AREAS[$this->area].": {$this->title}. {$this->responsible->full_name}, {$this->planned_on->format('d.m.Y')}";
    }

    /** The one who answers for it says how it goes, and so does whoever plans it. */
    public function canBeMovedBy(User $user): bool
    {
        return $user->editsPreparations() || $this->responsible_id === $user->id;
    }
}
