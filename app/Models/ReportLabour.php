<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * How much of a work of the daily report one master has done. Zero is an answer too: he was asked about and did none of it.
 * Null stands in the correction of a report whose accrual somebody has cancelled by hand: what was said about him does not count any more, and nobody has said it anew, see Accruing::carry().
 */
class ReportLabour extends Model
{
    protected $fillable = ['report_id', 'report_work_id', 'deal_id', 'quantity'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:4'];
    }

    public function report(): BelongsTo
    {
        return $this->belongsTo(DailyReport::class, 'report_id');
    }

    /** Null for what belongs to no work of the report: the hours of a machine. */
    public function work(): BelongsTo
    {
        return $this->belongsTo(ReportWork::class, 'report_work_id');
    }

    public function deal(): BelongsTo
    {
        return $this->belongsTo(Deal::class);
    }
}
