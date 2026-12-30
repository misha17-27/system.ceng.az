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

    protected $fillable = ['quantity', 'needed_on', 'note', 'excess_reason', 'for_site_id', 'form_key'];

    protected $attributes = ['status' => 'waiting'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:4', 'stock_quantity' => 'decimal:4', 'needed_on' => 'date'];
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(MaterialRequest::class, 'request_id');
    }

    /** The building that asks for general material. Nobody may know it yet. */
    public function forSite(): BelongsTo
    {
        return $this->belongsTo(Site::class, 'for_site_id');
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable')->orderBy('id');
    }

    /** The building that it is for, whatever the material is. */
    public function building(): ?int
    {
        return $this->item()->site->isGeneral() ? $this->for_site_id : $this->site_id;
    }

    /** Whether the buyer's decision about it stands. */
    public function isDecided(): bool
    {
        return $this->stock_quantity !== null && $this->status !== 'cancelled';
    }

    /** What the buyer has to buy, or null until the decision is made. */
    public function toBuy(): ?BigDecimal
    {
        // As they are in the database, see EstimateLine::number().
        return isset($this->attributes['stock_quantity']) ? decimal($this->attributes['quantity'])->minus(decimal($this->attributes['stock_quantity'])) : null;
    }
}
