<?php

namespace App\Models;

use App\Models\Concerns\HasItem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** From the store of one building to the store of another. Its own position is the one that the material leaves. */
class Transfer extends Model
{
    use HasItem;

    public const STATUSES = ['waiting' => 'Təsdiq gözləyir', 'confirmed' => 'Təsdiqlənib', 'refused' => 'Rədd edilib', 'withdrawn' => 'Geri götürülüb', 'cancelled' => 'Ləğv edilib'];

    /** It has moved something, or may still do so. */
    public const ALIVE = ['waiting', 'confirmed'];

    protected $fillable = ['project_id', 'number', 'owner', 'quantity', 'happened_on', 'reason', 'status', 'user_id', 'form_key'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:4', 'happened_on' => 'date', 'decided_at' => 'datetime', 'cancelled_at' => 'datetime'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function toSite(): BelongsTo
    {
        return $this->belongsTo(Site::class, 'to_site_id');
    }

    public function toLine(): BelongsTo
    {
        return $this->belongsTo(EstimateLine::class, 'to_line_id');
    }

    public function toExtra(): BelongsTo
    {
        return $this->belongsTo(ExtraMaterial::class, 'to_extra_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /** What the material is called where it arrives. */
    public function target(): EstimateLine|ExtraMaterial
    {
        return $this->to_line_id !== null ? $this->toLine : $this->toExtra;
    }

    public function setTarget(EstimateLine|ExtraMaterial $item): static
    {
        $this->to_site_id = $item->site_id;
        $this->to_line_id = $item instanceof EstimateLine ? $item->id : null;
        $this->to_extra_id = $item instanceof ExtraMaterial ? $item->id : null;

        return $this->setRelation($item instanceof EstimateLine ? 'toLine' : 'toExtra', $item);
    }

    /** That leave this position or come to it. */
    public function scopeAbout(Builder $query, EstimateLine|ExtraMaterial $item): void
    {
        [$from, $to] = $item instanceof EstimateLine ? ['estimate_line_id', 'to_line_id'] : ['extra_material_id', 'to_extra_id'];
        $query->where(fn (Builder $query) => $query->where($from, $item->id)->orWhere($to, $item->id));
    }

    public function title(): string
    {
        return "Köçürmə № {$this->number}";
    }
}
