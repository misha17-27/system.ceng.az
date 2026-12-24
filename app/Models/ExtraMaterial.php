<?php

namespace App\Models;

use App\Support\Text;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A material that is not in the estimate. It cannot be handed out until the estimator confirms it. */
class ExtraMaterial extends Model
{
    protected $fillable = ['project_id', 'site_id', 'name', 'unit', 'parent_line_id', 'drawing_lines', 'reason', 'user_id'];

    protected function casts(): array
    {
        return ['approved_at' => 'datetime', 'drawing_lines' => 'array'];
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(EstimateLine::class, 'parent_line_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function code(): string
    {
        return "{$this->site->code}-ƏM{$this->id}";
    }

    public function ref(): string
    {
        return 'e'.$this->id;
    }

    public function hint(): string
    {
        return 'Smetadan kənar material';
    }

    public function isApproved(): bool
    {
        return $this->approved_at !== null;
    }

    /** What it is, as DrawingLine::material(). */
    public function material(): string
    {
        return Text::key($this->site_id, $this->name, $this->unit);
    }

    /** A draft belongs to its author alone, and so does the material that stands only in it. */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $query->where(fn (Builder $query) => $query->where('user_id', $user->id)
            ->orWhereIn('id', MaterialRequestLine::select('extra_material_id')->whereNotNull('extra_material_id')->whereHas('request', fn (Builder $request) => $request->where('status', '!=', 'draft')))
            ->orWhereIn('id', InvoiceLine::select('extra_material_id')->whereNotNull('extra_material_id')->whereHas('invoice', fn (Builder $invoice) => $invoice->where('status', '!=', 'draft')))
            ->orWhereIn('id', StockMovement::select('extra_material_id')->whereNotNull('extra_material_id'))
            ->orWhereIn('id', ScheduleMaterial::select('extra_material_id')->whereNotNull('extra_material_id')));
    }

    /** Waiting for the estimator. Unsent drafts are nobody else's business yet, and what was cancelled needs no check. */
    public function scopeWaiting(Builder $query): void
    {
        $query->whereNull('approved_at')->wanted();
    }

    /** Somebody has asked for it and nobody has taken that back, or it is here already. */
    public function scopeWanted(Builder $query, bool $withDrafts = false): void
    {
        $query->where(fn (Builder $query) => $query
            ->whereIn('id', MaterialRequestLine::select('extra_material_id')->whereNotNull('extra_material_id')->where('status', '!=', 'cancelled')
                ->when(! $withDrafts, fn (Builder $query) => $query->whereHas('request', fn (Builder $request) => $request->where('status', '!=', 'draft'))))
            ->orWhereIn('id', InvoiceLine::select('extra_material_id')->whereNotNull('extra_material_id')->whereHas('invoice', fn (Builder $invoice) => $invoice->where('status', 'posted')))
            ->orWhereIn('id', StockMovement::select('extra_material_id')->whereNotNull('extra_material_id')->whereNull('reverses_id')->whereDoesntHave('reversal')));
    }

    /** Called when a draft line goes away: the material it introduced must not stay behind. */
    public function dropIfUnused(): void
    {
        foreach ([MaterialRequestLine::class, ReceiptLine::class, StockMovement::class, ReportMaterial::class, InvoiceLine::class, ScheduleMaterial::class] as $model) {
            if ($model::where('extra_material_id', $this->id)->exists()) {
                return;
            }
        }
        $this->delete();
    }
}
