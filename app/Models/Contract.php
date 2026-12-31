<?php

namespace App\Models;

use App\Support\Schedule\Workdays;
use Brick\Math\BigDecimal;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/** What was signed. The customer's details are kept here as they were on that day. */
class Contract extends Model
{
    protected $fillable = [
        'number', 'dated_on', 'amount', 'vat', 'starts_on', 'ends_on', 'payment_terms', 'advance', 'retention', 'difference_reason',
        'customer_name', 'customer_voen', 'customer_address', 'representative', 'manager_id',
    ];

    protected function casts(): array
    {
        return [
            'dated_on' => 'date', 'starts_on' => 'date', 'ends_on' => 'date', 'manager_id' => 'integer', 'unpriced' => 'integer',
            'amount' => 'decimal:2', 'advance' => 'decimal:2', 'retention' => 'decimal:2', 'estimate_amount' => 'decimal:2', 'budget' => 'decimal:2',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function offer(): BelongsTo
    {
        return $this->belongsTo(Offer::class);
    }

    public function manager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'manager_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Not "changes": Eloquent keeps something of its own under that name. */
    public function approvedChanges(): HasMany
    {
        return $this->hasMany(Change::class, 'project_id', 'project_id')->where('status', 'approved')->orderBy('decided_at')->orderBy('id');
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable')->orderBy('id');
    }

    public function title(): string
    {
        return "Müqavilə № {$this->number}";
    }

    /** What was signed and all that has been approved since. It is counted every time and stored nowhere. */
    public function sum(): BigDecimal
    {
        return $this->approvedChanges->reduce(fn (BigDecimal $sum, Change $change) => $sum->plus($change->amount), BigDecimal::of($this->amount));
    }

    /**
     * The last day with the working days of all approved changes. Without any it is the day that was signed, be it a Sunday.
     *
     * @param  ?CarbonInterface  $signed  another day than the one that stands in the contract now
     * @param  int  $more  the days of a change that is not approved yet
     */
    public function endsOn(?CarbonInterface $signed = null, int $more = 0): CarbonInterface
    {
        $signed ??= $this->ends_on;
        $days = (int) $this->approvedChanges->sum('days') + $more;

        return $days === 0 ? $signed : Workdays::day(Workdays::number($signed) + $days);
    }

    /**
     * The last approved change that has touched the estimate: since that day the percent is counted from another one, and may be less than the day before.
     *
     * @param  bool  $isAgreed  only one that the customer has agreed to: they know nothing of what the company has decided for itself, and their contract is not changed by it
     */
    public function lastInEstimate(bool $isAgreed = false): ?Change
    {
        return $this->approvedChanges->isEmpty() ? null : $this->approvedChanges()->has('lines')->when($isAgreed, fn (Builder $changes) => $changes->whereHas('answers', fn (Builder $sheets) => $sheets->where('in_force', true)))->reorder()->orderByDesc('decided_at')->orderByDesc('id')->first();
    }

    /** What was signed less what the accepted offer came to, or the estimates where there was no tender. Null if there was nothing to compare with. */
    public function difference(): ?BigDecimal
    {
        return $this->estimate_amount === null ? null : BigDecimal::of($this->amount)->minus($this->estimate_amount);
    }
}
