<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** An estimate as it was before the next version took its place. Its lines are in estimate_version_lines. */
class EstimateVersion extends Model
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return ['dated_on' => 'date'];
    }

    public function estimate(): BelongsTo
    {
        return $this->belongsTo(Estimate::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function name(): string
    {
        return "Versiya {$this->version}, ".Estimate::ORIGINS[$this->origin];
    }
}
