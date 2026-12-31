<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** The part of an accrual that belongs to one line of the estimate or to one building. Nobody has to say it: what is left stands as not divided. */
class AccrualShare extends Model
{
    /** What nobody has given to a line or a building. */
    public const REST = 'Bölünməyib';

    protected $fillable = ['accrual_id', 'estimate_line_id', 'site_id', 'amount', 'user_id'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'replaced_at' => 'datetime'];
    }

    public function accrual(): BelongsTo
    {
        return $this->belongsTo(Accrual::class);
    }

    public function line(): BelongsTo
    {
        return $this->belongsTo(EstimateLine::class, 'estimate_line_id');
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
