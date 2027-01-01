<?php

namespace App\Models;

use App\Models\Concerns\QuickRows;
use App\Support\Schedule\Workdays;
use Brick\Math\BigDecimal;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One work of the schedule: a line of the estimate or a part of it, with its days and the person who answers for it. The volume and the days count
 * once the schedule is approved. What waits for that is kept beside them, and so is what was approved first.
 */
class ScheduleTask extends Model
{
    use QuickRows;

    /** How it goes is counted from the reports and never stored, see App\Support\Schedule\PlannedWork. */
    public const STATES = [
        'draft' => 'Təsdiq gözləyir', 'new' => 'Başlanmayıb', 'unbegun' => 'Başlamalı idi', 'working' => 'İcrada', 'behind' => 'Geri qalır',
        'late' => 'Vaxtı keçib', 'done' => 'Bitib', 'gone' => 'Smetadan çıxarılıb', 'left' => 'Tamamlanmayıb',
    ];

    /** What is approved. */
    public const PLAN = ['quantity', 'starts_on', 'ends_on'];

    protected $fillable = ['project_id', 'estimate_line_id', 'title', 'responsible_id', 'executor', 'resource', 'user_id', 'form_key'];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:4', 'from_quantity' => 'decimal:4', 'first_quantity' => 'decimal:4', 'new_quantity' => 'decimal:4',
            'starts_on' => 'date', 'ends_on' => 'date', 'from_on' => 'date', 'first_starts_on' => 'date', 'first_ends_on' => 'date', 'new_starts_on' => 'date', 'new_ends_on' => 'date',
            'is_leaving' => 'boolean', 'responsible_id' => 'integer', 'over_at' => 'datetime',
        ];
    }

    public function volume(string $field): BigDecimal
    {
        return decimal($this->attributes[$field]);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function line(): BelongsTo
    {
        return $this->belongsTo(EstimateLine::class, 'estimate_line_id');
    }

    public function responsible(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsible_id');
    }

    /** What has to end before this one begins. */
    public function previous(): BelongsToMany
    {
        return $this->belongsToMany(self::class, 'schedule_links', 'task_id', 'previous_id')->whereNull('removed_in');
    }

    /** What waits for this one. */
    public function next(): BelongsToMany
    {
        return $this->belongsToMany(self::class, 'schedule_links', 'previous_id', 'task_id')->whereNull('removed_in');
    }

    public function materials(): HasMany
    {
        return $this->hasMany(ScheduleMaterial::class, 'task_id')->orderBy('id');
    }

    /** A new version of the schedule may have left it out. */
    public function scopePresent(Builder $query): void
    {
        $query->whereNull('removed_in');
    }

    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $query->whereIn('project_id', $user->visibleProjects()->select('projects.id'));
    }

    /** It has been approved at least once. */
    public function isInForce(): bool
    {
        return isset($this->attributes['quantity']);
    }

    /** Something about it waits to be approved. */
    public function isChanged(): bool
    {
        return $this->is_leaving || ! $this->isInForce() || isset($this->attributes['new_quantity']) || isset($this->attributes['new_starts_on']) || isset($this->attributes['new_ends_on']);
    }

    /** What the plan will be once it is approved. */
    public function wanted(string $field): string|CarbonInterface|null
    {
        return $this->{$this->wantedIn($field)};
    }

    /** The column that says it. */
    private function wantedIn(string $field): string
    {
        return isset($this->attributes["new_{$field}"]) ? "new_{$field}" : $field;
    }

    /** The same as day() and volume(). */
    public function wantedDay(string $field): string
    {
        return $this->day($this->wantedIn($field));
    }

    public function wantedVolume(): BigDecimal
    {
        return $this->volume($this->wantedIn('quantity'));
    }

    /** Writes down what is wanted. Where that is the plan in force, nothing waits. */
    public function want(BigDecimal|string $quantity, CarbonInterface|string $startsOn, CarbonInterface|string $endsOn): static
    {
        $day = fn (CarbonInterface|string $day) => $day instanceof CarbonInterface ? $day->format('Y-m-d') : $day;

        return $this->forceFill([
            'new_quantity' => $this->isInForce() && BigDecimal::of($quantity)->isEqualTo($this->quantity) ? null : (string) $quantity,
            'new_starts_on' => $this->starts_on?->format('Y-m-d') === $day($startsOn) ? null : $day($startsOn),
            'new_ends_on' => $this->ends_on?->format('Y-m-d') === $day($endsOn) ? null : $day($endsOn),
        ]);
    }

    /** How many working days it takes as it is wanted. */
    public function length(): int
    {
        return Workdays::between($this->wanted('starts_on'), $this->wanted('ends_on'));
    }

    /** "10.03.2027 – 20.03.2027", and one day is said once. */
    public static function days(CarbonInterface|string $from, CarbonInterface|string $to): string
    {
        return implode(' – ', array_unique(array_map(fn (CarbonInterface|string $day) => Carbon::parse($day)->format('d.m.Y'), [$from, $to])));
    }

    /** Beside something of its own building the title is enough. Beside what belongs to another one or to all of them it is said which of the equal works this is: "Bünövrə (B01-002)". */
    public function titleBeside(int $siteId): string
    {
        return $this->line->site_id === $siteId ? $this->title : "{$this->title} ({$this->line->code()})";
    }

    /** In one line for the journal. */
    public function said(): string
    {
        return "{$this->title} ({$this->line->code()}), ".qty($this->wanted('quantity'))." {$this->line->unit}, ".self::days($this->wanted('starts_on'), $this->wanted('ends_on'));
    }
}
