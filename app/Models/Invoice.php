<?php

namespace App\Models;

use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class Invoice extends Model
{
    public const STATUSES = [
        'draft' => 'Qaralama', 'posted' => 'Təsdiqlənib', 'cancelled' => 'Ləğv edilib',
        // Of a posted invoice, counted from the payments and never stored.
        'unpaid' => 'Ödənilməyib', 'part' => 'Qismən ödənilib', 'paid' => 'Ödənilib', 'overdue' => 'Vaxtı keçib',
    ];

    public const FIXED = 'Bu invoys artıq təsdiqlənib və dəyişmir. Səhvdirsə, onu ləğv edin və yenisini yazın.';

    protected $fillable = ['supplier_id', 'number', 'dated_on', 'due_on', 'discount', 'delivery', 'total', 'user_id', 'form_key'];

    protected $attributes = ['status' => 'draft'];

    protected function casts(): array
    {
        return ['dated_on' => 'date', 'due_on' => 'date', 'posted_at' => 'datetime', 'discount' => 'decimal:2', 'delivery' => 'decimal:2', 'total' => 'decimal:2'];
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(InvoiceLine::class)->orderBy('id');
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable')->orderBy('id');
    }

    /**
     * A draft belongs to its author alone, and only while they still write invoices and see every project in it.
     * One invoice may be for several projects: once it is posted, seeing one of them is enough to open it.
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $mine = $user->visibleProjects()->select('projects.id');
        $query->where(fn (Builder $query) => $query
            ->when($user->editsMoney(), fn (Builder $query) => $query->where(fn (Builder $query) => $query->where('status', 'draft')->where('user_id', $user->id)
                ->whereDoesntHave('lines', fn (Builder $query) => $query->whereNotIn('project_id', $mine))))
            ->orWhere(fn (Builder $query) => $query->where('status', '!=', 'draft')->whereHas('lines', fn (Builder $query) => $query->whereIn('project_id', $mine))));
    }

    /** The whole sum and the file tell about every project of the invoice, so they open only to those who see them all. */
    public function isWholeFor(User $user): bool
    {
        return $this->lines()->whereNotIn('project_id', $user->visibleProjects()->select('projects.id'))->doesntExist();
    }

    public function isDraft(): bool
    {
        return $this->status === 'draft';
    }

    /** Those that had to be paid by now, as in state(). Whether they are paid the payments say, see InvoiceRows::owed(). */
    public function scopePastDue(Builder $query): void
    {
        $query->where('due_on', '<', today()->format('Y-m-d'));
    }

    /** @param BigDecimal $left what is still to be paid of the amount */
    public function state(BigDecimal $amount, BigDecimal $left): string
    {
        return match (true) {
            $this->status !== 'posted' => $this->status,
            $left->isZero() => 'paid',
            $this->due_on !== null && $this->due_on->isBefore(today()) => 'overdue',
            $left->isLessThan($amount) => 'part',
            default => 'unpaid',
        };
    }

    public function title(): string
    {
        return self::called($this->number);
    }

    public static function called(string $number): string
    {
        return "İnvoys № {$number}";
    }
}
