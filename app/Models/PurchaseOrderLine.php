<?php

namespace App\Models;

use App\Models\Concerns\QuickRows;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PurchaseOrderLine extends Model
{
    use QuickRows;

    public $timestamps = false;

    protected $fillable = ['request_line_id', 'quantity', 'price', 'excess_reason', 'approval_id'];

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

    /** What the customer had agreed to when the order was placed. */
    public function approval(): BelongsTo
    {
        return $this->belongsTo(Approval::class);
    }

    /** @param array<int, BigDecimal> $received by order line, see Supply::received() */
    public function left(array $received): BigDecimal
    {
        return BigDecimal::max(decimal($this->attributes['quantity'])->minus($received[$this->id] ?? 0), 0);
    }

    /** @param ?BigDecimal $quantity if only so much of it is asked about */
    public function total(?BigDecimal $quantity = null): ?BigDecimal
    {
        // As they are in the database, see EstimateLine::number().
        return isset($this->attributes['price']) ? ($quantity ?? decimal($this->attributes['quantity']))->multipliedBy(decimal($this->attributes['price']))->toScale(2, RoundingMode::HalfUp) : null;
    }
}
