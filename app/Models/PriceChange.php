<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A purchase or labour price of the plan, as it was and as it became. */
class PriceChange extends Model
{
    public const FIELDS = ['purchase_price' => 'Alış', 'labor_price' => 'İşçilik'];

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return ['old_price' => 'decimal:4', 'new_price' => 'decimal:4'];
    }

    public function line(): BelongsTo
    {
        return $this->belongsTo(EstimateLine::class, 'estimate_line_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
