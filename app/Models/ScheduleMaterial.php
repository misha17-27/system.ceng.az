<?php

namespace App\Models;

use App\Models\Concerns\HasItem;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A material that has to be on the site when a work begins, and how many working days it takes to get it there. */
class ScheduleMaterial extends Model
{
    use HasItem;

    /** Working days that go by between the order and the work. Unknown is only how long the delivery takes. */
    public const TERMS = ['delivery_days', 'acceptance_days', 'approval_days', 'reserve_days'];

    protected $fillable = ['task_id', 'quantity', 'work_quantity', 'days_before', 'delivery_days', 'acceptance_days', 'approval_days', 'reserve_days'];

    protected $attributes = ['days_before' => 0, 'acceptance_days' => 0, 'approval_days' => 0, 'reserve_days' => 0];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:4', 'work_quantity' => 'decimal:4', 'days_before' => 'integer', 'delivery_days' => 'integer', 'acceptance_days' => 'integer', 'approval_days' => 'integer', 'reserve_days' => 'integer'];
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(ScheduleTask::class, 'task_id');
    }

    /** A newer version of the estimate has left it out, or has made a work without material of it. Then nobody buys it any more. */
    public function isGone(): bool
    {
        $item = $this->item();

        return $item instanceof EstimateLine && ($item->isRemoved() || $item->kind === 'work');
    }

    /** The work itself: as much of it is needed as there is work. */
    public function isOwn(): bool
    {
        return $this->quantity === null;
    }

    /** How much is needed for so much of the work. What somebody has written was meant for the volume that the work had then. */
    public function neededFor(BigDecimal|string $volume): BigDecimal
    {
        // As they are in the database, see EstimateLine::number().
        return $this->isOwn() ? BigDecimal::of($volume) : decimal($this->attributes['quantity'])->multipliedBy($volume)->dividedBy(decimal($this->attributes['work_quantity']), 4, RoundingMode::HalfUp);
    }

    /** The terms as they were written down: "Çatdırılma: 5 iş günü, ehtiyat: 2 iş günü." */
    public function termsText(): string
    {
        $said = $this->delivery_days === null ? ['Çatdırılma müddəti yazılmayıb'] : ["Çatdırılma: {$this->delivery_days} iş günü"];
        foreach (['acceptance_days' => 'qəbul', 'approval_days' => 'sifarişçinin təsdiqi', 'reserve_days' => 'ehtiyat'] as $field => $name) {
            if ($this->$field) {
                $said[] = "{$name}: {$this->$field} iş günü";
            }
        }
        if ($this->days_before) {
            $said[] = "işdən {$this->days_before} iş günü əvvəl sahədə olmalıdır";
        }

        return implode(', ', $said).'.';
    }

    /** How many working days before it is needed it has to be bought. */
    public function lead(): int
    {
        return (int) $this->delivery_days + $this->acceptance_days + $this->approval_days + $this->reserve_days;
    }
}
