<?php

namespace App\Models;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EstimateLine extends Model
{
    public const KINDS = ['work' => 'İş', 'material' => 'Material', 'both' => 'İş və material'];

    public $timestamps = false;

    protected function casts(): array
    {
        return ['quantity' => 'decimal:4', 'sale_price' => 'decimal:4', 'purchase_price' => 'decimal:4', 'labor_price' => 'decimal:4'];
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function estimate(): BelongsTo
    {
        return $this->belongsTo(Estimate::class);
    }

    public function ref(): string
    {
        return (string) $this->id;
    }

    /** The code is unique only inside one estimate, so the estimate's number goes next to it. */
    public function hint(): string
    {
        return collect(["Smeta {$this->estimate->number}", $this->section, $this->spec])->filter()->implode(', ');
    }

    /** Only materials outside the estimate wait for the estimator. */
    public function isApproved(): bool
    {
        return true;
    }

    public function code(): string
    {
        return self::codeOf($this->site->code, $this->seq);
    }

    public static function codeOf(string $site, string $seq): string
    {
        return $site.'-'.(ctype_digit($seq) ? str_pad($seq, 3, '0', STR_PAD_LEFT) : $seq);
    }

    /** Purchase + labour, or null while a price that applies is unknown. */
    public function unitCost(): ?BigDecimal
    {
        $purchase = $this->purchase_price ?? ($this->kind === 'work' ? '0' : null);
        if ($purchase === null || $this->labor_price === null) {
            return null;
        }

        return BigDecimal::of($purchase)->plus($this->labor_price);
    }

    public function saleTotal(): BigDecimal
    {
        return $this->saleOf(BigDecimal::of($this->quantity));
    }

    /** The same for a part of the line. */
    public function saleOf(BigDecimal $quantity): BigDecimal
    {
        return $quantity->multipliedBy($this->sale_price)->toScale(2, RoundingMode::HalfUp);
    }

    public function costTotal(): ?BigDecimal
    {
        $cost = $this->unitCost();

        return $cost === null ? null : $this->times($cost);
    }

    public function profit(): ?BigDecimal
    {
        $cost = $this->costTotal();

        return $cost === null ? null : $this->saleTotal()->minus($cost);
    }

    /** Each line is rounded to the qəpik on its own. */
    private function times(BigDecimal $price): BigDecimal
    {
        return $price->multipliedBy($this->quantity)->toScale(2, RoundingMode::HalfUp);
    }
}
