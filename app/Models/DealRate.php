<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** The price of some terms from a day on: of a month, a day, a unit, or the whole sum. What was corrected stays beside it with the day on which it was replaced. */
class DealRate extends Model
{
    protected $fillable = ['deal_id', 'starts_on', 'price', 'reason', 'user_id'];

    protected function casts(): array
    {
        return ['starts_on' => 'date', 'price' => 'decimal:4', 'replaced_at' => 'datetime'];
    }

    public function deal(): BelongsTo
    {
        return $this->belongsTo(Deal::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
