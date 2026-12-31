<?php

namespace App\Models;

use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class PurchaseOrder extends Model
{
    public const STATUSES = ['draft' => 'Qaralama', 'ordered' => 'Sifariş edilib', 'partial' => 'Qismən qəbul edilib', 'received' => 'Qəbul edilib', 'cancelled' => 'Ləğv edilib'];

    /** Goods may still arrive. */
    public const OPEN = ['ordered', 'partial'];

    public const FIXED = 'Bu sifariş artıq təchizatçıya verilib və ya ləğv edilib. Onun materialları və qiymətləri daha dəyişmir.';

    /** @var array<string, string> why it has just stayed a draft although somebody wanted to place it, by the field of the form. See App\Support\Approval\Clearance::objections() */
    public array $objections = [];

    protected $fillable = ['project_id', 'supplier_id', 'number', 'user_id', 'expected_on', 'delivery_cost', 'terms', 'status', 'form_key'];

    protected function casts(): array
    {
        return ['expected_on' => 'date', 'ordered_at' => 'datetime', 'delivery_cost' => 'decimal:2'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(PurchaseOrderLine::class, 'order_id')->orderBy('id');
    }

    /** Adds "materials": how many of them are ordered. One may stand in several lines, for several requests. */
    public function scopeWithMaterials(Builder $query): void
    {
        $query->withCount(['lines as materials' => fn (Builder $lines) => $lines->join('material_request_lines', 'material_request_lines.id', '=', 'request_line_id')
            ->select(DB::raw('count(distinct coalesce(-estimate_line_id, extra_material_id))'))]);
    }

    /** One waybill may be about several orders, so what has come is found by its lines. */
    public function receipts(): Builder
    {
        return Receipt::whereNotNull('posted_at')->whereIn('id', ReceiptLine::whereIn('order_line_id', $this->lines->modelKeys())->select('receipt_id'))->orderBy('id');
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }

    public function title(): string
    {
        return "Təchizatçıya sifariş № {$this->number}";
    }

    /** Lines with a known price plus delivery. Null: nothing of it is known, and that is not zero. */
    public function total(): ?BigDecimal
    {
        $known = $this->lines->map(fn (PurchaseOrderLine $line) => $line->total())->push($this->delivery_cost)->whereNotNull();

        return $known->isEmpty() ? null : $known->reduce(fn (BigDecimal $sum, BigDecimal|string $part) => $sum->plus($part), BigDecimal::zero()->toScale(2));
    }

    /**
     * What has not come yet is worth, line by line. The delivery is left out: it is no material that is missing.
     *
     * @param  array<int, BigDecimal>  $received  see Supply::received()
     * @return ?array{?BigDecimal, bool} the sum, null if nothing of it is known, and whether a price is missing in it. Null instead of both: nothing is waited for
     */
    public function rest(array $received): ?array
    {
        $lines = $this->lines->filter(fn (PurchaseOrderLine $line) => $this->isOpen() && $line->left($received)->isPositive());
        $known = $lines->map(fn (PurchaseOrderLine $line) => $line->total($line->left($received)))->whereNotNull();

        return $lines->isEmpty() ? null : [$known->isEmpty() ? null : BigDecimal::sum(...$known), $known->count() < $lines->count()];
    }

    public function totalText(): string
    {
        $total = $this->total();

        return $total === null ? 'məbləğ məlum deyil' : azn($total).' AZN'.($this->hasUnknownPrice() ? ' (natamam)' : '');
    }

    public function hasUnknownPrice(): bool
    {
        return $this->lines->contains(fn (PurchaseOrderLine $line) => $line->price === null);
    }
}
