<?php

namespace App\Models;

use App\Models\Concerns\QuickRows;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** The volume of one line of the estimate, for this day only. */
class ReportWork extends Model
{
    use QuickRows;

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

    /** Which masters have done how much of it. */
    public function labours(): HasMany
    {
        return $this->hasMany(ReportLabour::class)->orderBy('id');
    }

    /** As the foreman wrote it. Approval only splits it in two. */
    public function whole(): BigDecimal
    {
        return BigDecimal::of($this->quantity)->plus($this->extra_quantity ?? 0);
    }

    /**
     * How much of it the estimate does not have. That part is kept, but does not count for the percent of completion.
     *
     * @param  BigDecimal|int|null  $before  what other reports have done of this line; null if the report is approved: then it is history and compares itself with nothing
     */
    public function over(BigDecimal|int|null $before): BigDecimal
    {
        return $before === null ? BigDecimal::of($this->extra_quantity) : BigDecimal::min(BigDecimal::max($this->whole()->plus($before)->minus($this->line->plan()), 0), $this->whole());
    }
}
