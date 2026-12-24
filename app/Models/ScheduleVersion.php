<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** The schedule was approved: by whom, when, why, and what has changed with it. */
class ScheduleVersion extends Model
{
    protected $fillable = ['project_id', 'number', 'reason', 'changes', 'ends_on', 'user_id', 'form_key'];

    protected function casts(): array
    {
        return ['changes' => 'array', 'ends_on' => 'date'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
