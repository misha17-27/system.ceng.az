<?php

namespace App\Models;

use App\Models\Concerns\HasItem;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class InvoiceLine extends Model
{
    use HasItem;

    public $timestamps = false;

    protected $fillable = ['project_id', 'receipt_line_id', 'quantity', 'price', 'discount', 'delivery', 'is_labour', 'form_key'];

    protected $attributes = ['discount' => '0.00', 'delivery' => '0.00', 'is_labour' => false];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:4', 'price' => 'decimal:4', 'discount' => 'decimal:2', 'delivery' => 'decimal:2', 'is_labour' => 'boolean'];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function receiptLine(): BelongsTo
    {
        return $this->belongsTo(ReceiptLine::class);
    }

    /** What has been said about installation in the price of these goods. The last one counts, the others say how it was before. */
    public function labours(): HasMany
    {
        return $this->hasMany(InvoiceLineLabour::class)->orderBy('id');
    }

    /** As on the paper, before the discount and the delivery. Null while the price is not typed. */
    public function total(): ?BigDecimal
    {
        return $this->price === null ? null : BigDecimal::of($this->quantity)->multipliedBy($this->price)->toScale(2, RoundingMode::HalfUp);
    }
}
