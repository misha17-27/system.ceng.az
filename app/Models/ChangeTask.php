<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** What a request does to one work of the schedule: how much more or less of it, and by how many working days its first and its last day move. Without a quantity the work leaves the schedule. */
class ChangeTask extends Model
{
    public $timestamps = false;

    protected $fillable = ['task_id', 'quantity', 'starts', 'ends'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:4', 'starts' => 'integer', 'ends' => 'integer'];
    }

    public function change(): BelongsTo
    {
        return $this->belongsTo(Change::class);
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(ScheduleTask::class);
    }
}
