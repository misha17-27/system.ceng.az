<?php

namespace App\Models;

use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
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

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable')->orderBy('id');
    }

    public function title(): string
    {
        return "Müqavilə № {$this->number}";
    }

    /** What was signed less what the accepted offer came to, or the estimates where there was no tender. Null if there was nothing to compare with. */
    public function difference(): ?BigDecimal
    {
        return $this->estimate_amount === null ? null : BigDecimal::of($this->amount)->minus($this->estimate_amount);
    }
}
