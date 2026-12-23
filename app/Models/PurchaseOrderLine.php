<?php

namespace App\Models;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PurchaseOrderLine extends Model
{
    public $timestamps = false;

    protected $fillable = ['request_line_id', 'quantity', 'price', 'excess_reason'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:4', 'price' => 'decimal:4'];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'order_id');
    }

    public function requestLine(): BelongsTo
    {
        return $this->belongsTo(MaterialRequestLine::class, 'request_line_id');
    }

    public function total(): ?BigDecimal
    {
        return $this->price === null ? null : BigDecimal::of($this->quantity)->multipliedBy($this->price)->toScale(2, RoundingMode::HalfUp);
    }
}
