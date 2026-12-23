<?php

namespace App\Models;

use App\Models\Concerns\HasItem;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Material used up on the site that day. It leaves the balance when the report is approved. */
class ReportMaterial extends Model
{
    use HasItem;

    public $timestamps = false;

    protected $fillable = ['report_id', 'owner', 'quantity'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:4'];
    }

    public function report(): BelongsTo
    {
        return $this->belongsTo(DailyReport::class, 'report_id');
    }
}
