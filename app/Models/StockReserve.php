<?php

namespace App\Models;

use App\Models\Concerns\HasItem;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Puts something in the store aside, or takes some of it back. What is kept for whom is the sum of these rows, see App\Support\Supply\Kept, and none of them ever changes. */
class StockReserve extends Model
{
    use HasItem;

    public const UPDATED_AT = null;

    protected $fillable = ['project_id', 'for_site_id', 'owner', 'quantity', 'request_line_id', 'is_claim', 'movement_id', 'cause', 'spare', 'reason', 'user_id', 'form_key'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:4', 'spare' => 'decimal:4', 'is_claim' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('What was put aside is corrected by another row.'));
        static::deleting(fn () => throw new LogicException('What was put aside is corrected by another row.'));
    }

    public function forSite(): BelongsTo
    {
        return $this->belongsTo(Site::class, 'for_site_id');
    }

    public function requestLine(): BelongsTo
    {
        return $this->belongsTo(MaterialRequestLine::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
