<?php

namespace App\Models;

use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

/** Money that came, left or moved between accounts. It never changes: a mistake is corrected by the opposite operation. */
class MoneyOperation extends Model
{
    public const UPDATED_AT = null;

    public const KINDS = [
        'customer_income' => 'Sifarişçidən daxilolma', 'supplier_payment' => 'Təchizatçıya ödəniş', 'expense_payment' => 'Xərcin ödənişi',
        'supplier_refund' => 'Təchizatçıdan qaytarılan pul', 'transfer' => 'Köçürmə', 'correction' => 'Qalığın düzəlişi',
    ];

    public const PAYMENTS = ['supplier_payment', 'expense_payment'];

    protected $fillable = ['kind', 'from_account_id', 'to_account_id', 'project_id', 'supplier_id', 'amount', 'happened_on', 'document', 'reason', 'reverses_id', 'user_id', 'form_key'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'happened_on' => 'date'];
    }

    protected static function booted(): void
    {
        static::creating(function (MoneyOperation $operation) {
            if (! BigDecimal::of($operation->amount)->isPositive() || $operation->from_account_id === $operation->to_account_id) {
                throw new LogicException('An operation needs a positive amount and two different ends.');
            }
        });
        static::updating(fn () => throw new LogicException('A money operation cannot be changed.'));
        static::deleting(fn () => throw new LogicException('A money operation cannot be deleted.'));
    }

    public function fromAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'from_account_id');
    }

    public function toAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'to_account_id');
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(PaymentAllocation::class, 'operation_id')->orderBy('id');
    }

    public function reversal(): HasOne
    {
        return $this->hasOne(MoneyOperation::class, 'reverses_id');
    }

    public function reverses(): BelongsTo
    {
        return $this->belongsTo(MoneyOperation::class, 'reverses_id');
    }

    /** Payments, or another kind with allocations, that say something about one of the person's projects. */
    public function scopePaymentsFor(Builder $query, User $user, array $kinds = self::PAYMENTS): void
    {
        $query->whereIn('kind', $kinds)->whereNull('reverses_id')
            ->whereHas('allocations', fn (Builder $query) => $query->whereIn('project_id', $user->visibleProjects()->select('projects.id')));
    }

    public function isPayment(): bool
    {
        return in_array($this->kind, self::PAYMENTS, true);
    }

    /** @param array<int> $projectIds the ones a person sees; a transfer or a correction is about no project at all */
    public function isWithin(array $projectIds): bool
    {
        return array_diff([...$this->allocations->pluck('project_id'), ...array_filter([$this->project_id])], $projectIds) === [];
    }

    /** What it was for. This is told only about one's own projects, see isWithin(). */
    public function about(): string
    {
        return collect([
            $this->supplier?->name, $this->allocations->first()?->expense?->payee, $this->project?->title() ?? $this->allocations->map(fn (PaymentAllocation $part) => $part->project->title())->unique()->implode(', '), $this->document,
        ])->filter()->implode(', ');
    }

    public function title(): string
    {
        return $this->isPayment() ? "Ödəniş № {$this->id}" : self::KINDS[$this->kind]." № {$this->id}";
    }
}
