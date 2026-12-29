<?php

namespace App\Models;

use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One person or crew on one day in one project. Without a mark nobody knows whether they came, and that is no absence. */
class Attendance extends Model
{
    /** What the buttons say => how much of the day it is. */
    public const SHARES = ['1' => 'Gəlib', '0.5' => 'Yarım gün', '0' => 'Gəlməyib'];

    protected $fillable = ['project_id', 'performer_id', 'work_date', 'share', 'people', 'user_id'];

    protected function casts(): array
    {
        return ['work_date' => 'date', 'share' => 'decimal:2', 'people' => 'integer'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function performer(): BelongsTo
    {
        return $this->belongsTo(Performer::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** The wage of a day worker that has paid this day already. */
    public function accrual(): BelongsTo
    {
        return $this->belongsTo(Accrual::class);
    }

    /** Which of the buttons it was: "1", "0.5", "0". */
    public function answer(): string
    {
        return (string) BigDecimal::of($this->share)->strippedOfTrailingZeros();
    }
}
