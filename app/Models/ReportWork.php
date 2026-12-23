<?php

namespace App\Models;

use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** The volume of one line of the estimate, for this day only. */
class ReportWork extends Model
{
    public $timestamps = false;

    protected $fillable = ['report_id', 'estimate_line_id', 'quantity', 'extra_quantity'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:4', 'extra_quantity' => 'decimal:4'];
    }

    public function report(): BelongsTo
    {
        return $this->belongsTo(DailyReport::class, 'report_id');
    }

    public function line(): BelongsTo
    {
        return $this->belongsTo(EstimateLine::class, 'estimate_line_id');
    }

    /** As the foreman wrote it. Approval only splits it in two. */
    public function whole(): BigDecimal
    {
        return BigDecimal::of($this->quantity)->plus($this->extra_quantity ?? 0);
    }
}
