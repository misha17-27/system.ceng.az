<?php

namespace App\Models;

use App\Models\Concerns\QuickRows;
use App\Support\Text;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A material that is not in the estimate. It cannot be handed out until the estimator confirms it. */
class ExtraMaterial extends Model
{
    use QuickRows;

    protected $fillable = ['project_id', 'site_id', 'name', 'unit', 'parent_line_id', 'drawing_lines', 'reason', 'user_id', 'line_id'];

    protected function casts(): array
    {
        return ['approved_at' => 'datetime', 'drawing_lines' => 'array'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(EstimateLine::class, 'parent_line_id');
    }

    /** What it has become in the estimate with a change of the contract. What was bought for it still lies under its own code, see DrawingCheck. */
    public function line(): BelongsTo
    {
        return $this->belongsTo(EstimateLine::class);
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
        return 'Smetadan kənar material'.($this->parent_line_id ? ', əlavə detal' : '');
    }

    /** No estimate has it, so there is no version to name, see EstimateLine. */
    public function chosenHint(): string
    {
        return $this->hint();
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
            ->orWhereExists(self::rows(MaterialRequestLine::class)->whereHas('request', fn (Builder $request) => $request->where('status', '!=', 'draft')))
            ->orWhereExists(self::rows(InvoiceLine::class)->whereHas('invoice', fn (Builder $invoice) => $invoice->where('status', '!=', 'draft')))
            ->orWhereExists(self::rows(StockMovement::class))
            ->orWhereExists(self::rows(ScheduleMaterial::class))
            ->orWhereExists(self::rows(ChangeLine::class))
            ->orWhereExists(self::rows(ApprovalItem::class)->when(! $user->editsApprovals(), fn (Builder $query) => $query->whereHas('approval', fn (Builder $approval) => $approval->whereNotNull('sent_at'))))
            ->orWhereExists(self::arriving()));
    }

    /** What that table says about the material in question. There are few of these materials and very many rows there, so each of them is looked up. */
    private static function rows(string $model): Builder
    {
        return $model::query()->selectRaw('1')->whereColumn('extra_material_id', 'extra_materials.id');
    }

    /** What another building gives, once it is allowed, see Transfer::target(). */
    private static function arriving(): Builder
    {
        return Transfer::query()->selectRaw('1')->whereColumn('to_extra_id', 'extra_materials.id');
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
            ->whereExists(self::rows(MaterialRequestLine::class)->where('status', '!=', 'cancelled')
                ->when(! $withDrafts, fn (Builder $query) => $query->whereHas('request', fn (Builder $request) => $request->where('status', '!=', 'draft'))))
            ->orWhereExists(self::rows(InvoiceLine::class)->whereHas('invoice', fn (Builder $invoice) => $invoice->where('status', 'posted')))
            ->orWhereExists(self::rows(StockMovement::class)->whereNull('reverses_id')->whereDoesntHave('reversal'))
            ->orWhereExists(self::arriving()->whereIn('status', Transfer::ALIVE)));
    }

    /** Some paper speaks of it, be it a draft. What was cancelled or turned back does not count. */
    public function scopeStanding(Builder $query): void
    {
        $query->where(fn (Builder $query) => $query->wanted(withDrafts: true)
            ->orWhereExists(self::rows(ReceiptLine::class)->whereHas('receipt', fn (Builder $receipt) => $receipt->whereNull('posted_at')))
            ->orWhereExists(self::rows(InvoiceLine::class)->whereHas('invoice', fn (Builder $invoice) => $invoice->where('status', 'draft')))
            ->orWhereExists(self::rows(ScheduleMaterial::class))
            ->orWhereExists(self::rows(ApprovalItem::class)));
    }

    /** Called when a draft line goes away: the material it introduced must not stay behind. */
    public function dropIfUnused(): void
    {
        foreach ([MaterialRequestLine::class, ReceiptLine::class, StockMovement::class, ReportMaterial::class, InvoiceLine::class, ScheduleMaterial::class, ApprovalItem::class, Transfer::class, ChangeLine::class] as $model) {
            if ($model::where('extra_material_id', $this->id)->exists()) {
                return;
            }
        }
        if (Transfer::where('to_extra_id', $this->id)->exists()) {
            return;
        }
        $this->delete();
        // By its name or by the drawing that it came from, it could say that what stands under several codes is the same.
        Project::mustWarn($this->project_id);
    }
}
