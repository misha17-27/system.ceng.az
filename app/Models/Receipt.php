<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class Receipt extends Model
{
    public const FIXED = 'Bu qəbul artıq təsdiqlənib və dəyişmir.';

    public const SOURCES = ['company' => 'Şirkət alıb', 'customer' => 'Sifarişçi verib'];

    protected $fillable = ['project_id', 'supplier_id', 'order_id', 'user_id', 'waybill_number', 'received_on', 'source', 'form_key'];

    protected function casts(): array
    {
        return ['received_on' => 'date', 'posted_at' => 'datetime'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'order_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(ReceiptLine::class)->orderBy('id');
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable')->orderBy('id');
    }

    /** A draft belongs to its author alone until it is posted. */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $query->whereIn('project_id', $user->visibleProjects()->select('projects.id'))
            ->where(fn (Builder $query) => $query->whereNotNull('posted_at')->orWhere('user_id', $user->id));
    }

    public function title(): string
    {
        return $this->waybill_number ? "Qəbul, qaimə № {$this->waybill_number}" : "Qəbul № {$this->id}";
    }

    public function sourceText(): string
    {
        return $this->supplier?->name ?? self::SOURCES[$this->source];
    }
}
