<?php

namespace App\Models;

use App\Models\Concerns\HasItem;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

/** A posted movement never changes. A mistake is corrected by a reverse movement. */
class StockMovement extends Model
{
    use HasItem;

    public const UPDATED_AT = null;

    public const KINDS = [
        'receipt' => 'Qəbul', 'issue' => 'Sahəyə verildi', 'return' => 'Anbara qaytarıldı',
        'supplier_return' => 'Təchizatçıya qaytarıldı', 'write_off' => 'Silindi', 'use' => 'İstifadə olundu', 'transfer' => 'Binalar arası köçürmə',
    ];

    public const OWNERS = ['company' => 'Şirkətin materialı', 'customer' => 'Sifarişçinin materialı'];

    public const PLACES = ['stock' => 'Anbar', 'site' => 'Sahə'];

    protected $fillable = ['project_id', 'owner', 'kind', 'from_place', 'to_place', 'quantity', 'unit_price', 'receipt_line_id', 'report_material_id', 'reverses_id', 'for_site_id', 'transfer_id', 'user_id', 'given_by', 'taken_by', 'reason', 'happened_on', 'form_key'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:4', 'unit_price' => 'decimal:4', 'happened_on' => 'date'];
    }

    protected static function booted(): void
    {
        static::creating(function (StockMovement $movement) {
            if (! BigDecimal::of($movement->quantity)->isPositive() || $movement->from_place === $movement->to_place) {
                throw new LogicException('A movement needs a positive quantity and two different places.');
            }
        });
        static::updating(fn () => throw new LogicException('A posted movement cannot be changed.'));
        static::deleting(fn () => throw new LogicException('A posted movement cannot be deleted.'));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function receiptLine(): BelongsTo
    {
        return $this->belongsTo(ReceiptLine::class);
    }

    public function reportMaterial(): BelongsTo
    {
        return $this->belongsTo(ReportMaterial::class);
    }

    /** The building that general material was handed out for, came back from or was used up in. */
    public function forSite(): BelongsTo
    {
        return $this->belongsTo(Site::class, 'for_site_id');
    }

    public function transfer(): BelongsTo
    {
        return $this->belongsTo(Transfer::class);
    }

    public function reversal(): HasOne
    {
        return $this->hasOne(StockMovement::class, 'reverses_id');
    }

    /** Used up the moment it came. What an approved report has used up has no receipt behind it. */
    public function isDirectUse(): bool
    {
        return $this->kind === 'use' && $this->receipt_line_id !== null;
    }

    public function title(): string
    {
        return $this->isDirectUse() ? 'Dərhal istifadə olundu' : self::KINDS[$this->kind];
    }
}
