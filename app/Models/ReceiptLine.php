<?php

namespace App\Models;

use App\Models\Concerns\HasItem;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Collection;

class ReceiptLine extends Model
{
    use HasItem;

    public $timestamps = false;

    protected $fillable = ['order_line_id', 'quantity', 'price', 'form_key', 'fits', 'misfit', 'approval_id', 'used_up'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:4', 'price' => 'decimal:4', 'fits' => 'boolean', 'used_up' => 'boolean'];
    }

    public function receipt(): BelongsTo
    {
        return $this->belongsTo(Receipt::class);
    }

    public function orderLine(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrderLine::class, 'order_line_id');
    }

    /** What the customer has agreed to, and what this was compared with. */
    public function approval(): BelongsTo
    {
        return $this->belongsTo(Approval::class);
    }

    /** What of it never lay in the store. */
    public function uses(): HasMany
    {
        return $this->hasMany(ReceiptUse::class)->orderBy('site_id');
    }

    /** The same of everything that has come on this waybill: such a receipt is turned back wholly or not at all. */
    public function usesOfReceipt(): HasManyThrough
    {
        return $this->hasManyThrough(ReceiptUse::class, self::class, 'receipt_id', 'receipt_line_id', 'receipt_id');
    }

    /** How much of it never lay in the store. */
    public function usedAtOnce(): BigDecimal
    {
        return self::sum($this->uses);
    }

    /** The part of it that another building than this one has used up. Null: nobody knows who has asked for it, so nobody has taken it from anybody. */
    public function usedElsewhere(?int $site): BigDecimal
    {
        return self::sum($site === null ? collect() : $this->uses->where('site_id', '!=', $site));
    }

    /** @param Collection<int, ReceiptUse> $uses */
    private static function sum(Collection $uses): BigDecimal
    {
        return $uses->reduce(fn (BigDecimal $sum, ReceiptUse $use) => $sum->plus($use->quantity), BigDecimal::zero());
    }

    /** "Bina 01, 60 m³; Bina 02, 30 m³" */
    public function usesText(): string
    {
        return $this->uses->map(fn (ReceiptUse $use) => "{$use->site->name}, ".qty($use->quantity)." {$this->item()->unit}")->implode('; ');
    }

    /** What the page has shown of it goes back with the form: another window may have changed it since. */
    public function usesMark(): string
    {
        return $this->uses->isEmpty() ? '' : seen($this->uses->map->only(['site_id', 'quantity'])->values()->all());
    }

    /** The movement that brought this line to the store. */
    public function movement(): HasOne
    {
        return $this->hasOne(StockMovement::class)->where('kind', 'receipt')->whereNull('reverses_id');
    }
}
