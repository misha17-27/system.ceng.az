<?php

namespace App\Models;

use App\Models\Concerns\HasItem;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class ReceiptLine extends Model
{
    use HasItem;

    public $timestamps = false;

    protected $fillable = ['order_line_id', 'quantity', 'price', 'form_key'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:4', 'price' => 'decimal:4'];
    }

    public function receipt(): BelongsTo
    {
        return $this->belongsTo(Receipt::class);
    }

    public function orderLine(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrderLine::class, 'order_line_id');
    }

    /** The movement that brought this line to the store. */
    public function movement(): HasOne
    {
        return $this->hasOne(StockMovement::class)->where('kind', 'receipt')->whereNull('reverses_id');
    }
}
