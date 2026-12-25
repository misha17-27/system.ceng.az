<?php

namespace App\Models;

use App\Models\Concerns\HasItem;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class MaterialRequestLine extends Model
{
    use HasItem;

    public const STATUSES = ['waiting' => 'Qərar gözləyir', 'progress' => 'Təmin olunur', 'partial' => 'Qismən təmin olunub', 'done' => 'Təmin olunub', 'cancelled' => 'Ləğv edilib'];

    protected $fillable = ['quantity', 'needed_on', 'note', 'excess_reason', 'form_key'];

    protected $attributes = ['status' => 'waiting'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:4', 'stock_quantity' => 'decimal:4', 'needed_on' => 'date'];
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(MaterialRequest::class, 'request_id');
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable')->orderBy('id');
    }

    /** What the buyer has to buy, or null until the decision is made. */
    public function toBuy(): ?BigDecimal
    {
        // As they are in the database, see EstimateLine::number().
        return isset($this->attributes['stock_quantity']) ? decimal($this->attributes['quantity'])->minus(decimal($this->attributes['stock_quantity'])) : null;
    }
}
