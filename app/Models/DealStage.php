<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A part of a whole sum. All of them together are that sum, and each is accrued once. */
class DealStage extends Model
{
    public $timestamps = false;

    protected $fillable = ['deal_id', 'position', 'name', 'amount'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2'];
    }

    public function deal(): BelongsTo
    {
        return $this->belongsTo(Deal::class);
    }
}
