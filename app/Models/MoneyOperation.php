<?php

namespace App\Models;

use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use LogicException;

/** Money that came, left or moved between accounts. It never changes: a mistake is corrected by the opposite operation. */
class MoneyOperation extends Model
{
    public const UPDATED_AT = null;

    public const KINDS = [
        'customer_income' => 'Sifarişçidən daxilolma', 'supplier_payment' => 'Təchizatçıya ödəniş', 'performer_payment' => 'Usta və texnika ödənişi', 'expense_payment' => 'Xərcin ödənişi',
        'supplier_refund' => 'Təchizatçıdan qaytarılan pul', 'customer_refund' => 'Sifarişçiyə qaytarılıb', 'transfer' => 'Köçürmə', 'correction' => 'Qalığın düzəlişi',
    ];

    public const PAYMENTS = ['supplier_payment', 'performer_payment', 'expense_payment'];

    /** All that somebody reads about the payment of a master who sees the cash, but not what people earn. */
    public const WAGE = 'Ustalar və texnika';

    /** Of a payment to a master. The system says it itself, see Money::payPerformer(). */
    public const PURPOSES = ['advance' => 'Avans', 'part' => 'Qismən', 'last' => 'Son ödəniş'];

    /** Of the money of a customer. Whoever writes it down chooses. */
    public const INCOMES = ['advance' => 'Avans', 'part' => 'Aralıq ödəniş', 'last' => 'Yekun ödəniş'];

    /** Written before anybody was asked what it was for. */
    public const UNSAID = 'növü yazılmayıb';

    protected $fillable = ['kind', 'from_account_id', 'to_account_id', 'project_id', 'supplier_id', 'performer_id', 'purpose', 'list_key', 'amount', 'happened_on', 'document', 'reason', 'reverses_id', 'user_id', 'form_key'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'happened_on' => 'date'];
    }

    protected static function booted(): void
    {
        static::creating(fn (MoneyOperation $operation) => $operation->mustMove());
        static::updating(fn () => throw new LogicException('A money operation cannot be changed.'));
        static::deleting(fn () => throw new LogicException('A money operation cannot be deleted.'));
    }

    /** Some money goes from one place to another. Written one by one this is asked by itself, and whoever writes many at once has to ask. */
    public function mustMove(): void
    {
        if (! BigDecimal::of($this->amount)->isPositive() || $this->from_account_id === $this->to_account_id) {
            throw new LogicException('An operation needs a positive amount and two different ends.');
        }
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

    /** The master, the crew, the contractor or the owner of a machine who was paid. */
    public function performer(): BelongsTo
    {
        return $this->belongsTo(Performer::class);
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

    /** The paper of a payment to a master or of the money of a customer. Of payments that were written as one list it hangs on the first of them, and the others find it by their list_key. */
    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable')->orderBy('id');
    }

    /** Payments, or another kind with allocations, that say something about one of the person's projects. What people earn is not for everybody who sees the money. */
    public function scopePaymentsFor(Builder $query, User $user, array $kinds = self::PAYMENTS): void
    {
        $query->whereIn('kind', $user->seesWages() ? $kinds : array_diff($kinds, ['performer_payment']))->whereNull('reverses_id')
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

    /** Without the balance adding up nobody would believe it, so such a payment stands in the list, but only as a sum: no name, no project, no paper. */
    public function isHiddenFrom(User $user): bool
    {
        return $this->kind === 'performer_payment' && ! $user->seesWages();
    }

    /** What kind of operation this is, as far as this person may know. */
    public function kindFor(User $user): string
    {
        return $this->isHiddenFrom($user) ? self::WAGE : self::KINDS[$this->kind];
    }

    /** What it was for. This is told only about one's own projects, see isWithin(). */
    public function about(User $user): string
    {
        return $this->isHiddenFrom($user) ? '' : collect([
            $this->supplier?->name ?? $this->performer?->name, $this->purposeName(), $this->allocations->first()?->expense?->payee,
            $this->project?->title() ?? $this->allocations->map(fn (PaymentAllocation $part) => $part->project->title())->unique()->implode(', '), $this->document,
        ])->filter()->implode(', ');
    }

    /** "Avans", "Qismən", "Yekun ödəniş". Null for operations that have no purpose of their own. */
    public function purposeName(): ?string
    {
        return match ($this->kind) {
            'performer_payment' => self::PURPOSES[$this->purpose] ?? null,
            'customer_income' => self::INCOMES[$this->purpose] ?? self::UNSAID,
            default => null,
        };
    }

    public function title(): string
    {
        return $this->isPayment() ? "Ödəniş № {$this->id}" : self::KINDS[$this->kind]." № {$this->id}";
    }
}
