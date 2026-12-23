<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/** Money spent on a project without an invoice: work, transport, rent. While it is not paid, it is a debt. */
class Expense extends Model
{
    public const STATUSES = ['unpaid' => 'Ödənilməyib', 'part' => 'Qismən ödənilib', 'paid' => 'Ödənilib', 'cancelled' => 'Ləğv edilib'];

    protected $fillable = ['project_id', 'estimate_line_id', 'category_id', 'payee', 'amount', 'spent_on', 'user_id', 'form_key'];

    protected function casts(): array
    {
        return ['spent_on' => 'date', 'cancelled_at' => 'datetime', 'amount' => 'decimal:2'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function estimateLine(): BelongsTo
    {
        return $this->belongsTo(EstimateLine::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ExpenseCategory::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(PaymentAllocation::class)->orderBy('id');
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable')->orderBy('id');
    }

    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $query->whereIn('project_id', $user->visibleProjects()->select('projects.id'));
    }

    public function title(): string
    {
        return "Xərc № {$this->id}";
    }
}
