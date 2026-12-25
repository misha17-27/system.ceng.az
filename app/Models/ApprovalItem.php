<?php

namespace App\Models;

use App\Models\Concerns\HasItem;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One of the positions that a question to the customer is about, and how much of it there will be altogether. */
class ApprovalItem extends Model
{
    use HasItem;

    public $timestamps = false;

    protected $fillable = ['quantity'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:4'];
    }

    public function approval(): BelongsTo
    {
        return $this->belongsTo(Approval::class);
    }
}
