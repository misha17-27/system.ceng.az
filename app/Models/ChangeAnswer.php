<?php

namespace App\Models;

use App\Support\Change\ChangeSums;
use App\Support\Text;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * One sheet: a request as the customer has read it, in the cabinet or on paper, and what was answered. Only who has seen it and the answer are written into it later on.
 * The answer is about these very lines, this sum and these days, see App\Support\Change\ChangeSums::isSame().
 */
class ChangeAnswer extends Model
{
    /** What the customer may say, and what stands on the button. */
    public const ANSWERS = ['yes' => 'Razıyam', 'no' => 'Razı deyiləm'];

    /** Of a sheet in a list. Its rows are left out: there may be thousands of them. */
    public const SHORT = ['id', 'change_id', 'what', 'amount', 'vat', 'days', 'answer_by', 'sent_at', 'seen_by', 'seen_at', 'answer', 'user_id', 'answered_at', 'in_force', 'name', 'dated_on'];

    protected $fillable = ['what', 'lines', 'amount', 'vat', 'amount_reason', 'days', 'days_reason', 'files', 'answer_by', 'form_key'];

    protected function casts(): array
    {
        return ['lines' => 'array', 'files' => 'array', 'amount' => 'decimal:2', 'days' => 'integer', 'answer_by' => 'date', 'sent_at' => 'datetime', 'seen_at' => 'datetime', 'answered_at' => 'datetime', 'in_force' => 'boolean', 'dated_on' => 'date'];
    }

    public function change(): BelongsTo
    {
        return $this->belongsTo(Change::class);
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by');
    }

    /** Whoever of the customer has opened it first. */
    public function viewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'seen_by');
    }

    /** The representative, or whoever has written the answer down from a paper. */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** The paper that the customer has signed. */
    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable')->orderBy('id');
    }

    /** The notification of those who have to answer. It leads to the page of the customer, see Notice::url(). */
    public function subject(): string
    {
        return "agreement:{$this->change->project_id}/{$this->id}";
    }

    public function isOnPaper(): bool
    {
        return $this->name !== null;
    }

    /** The customer has got it, and nobody has answered yet or asked for it back. */
    public function isWaiting(): bool
    {
        return $this->sent_at !== null && $this->answer === null && $this->change->status === 'asked';
    }

    public function isOverdue(): bool
    {
        return $this->isWaiting() && $this->answer_by->isBefore(today());
    }

    /** What a signature under this sheet is about: its rows, its sum with or without VAT and its days, with the reasons that somebody has written for them. Where there are no rows, only the words say what it is for. */
    public function mark(): string
    {
        return seen([$this->days, $this->amount, BigDecimal::of($this->amount)->isZero() ? null : $this->vat, ChangeSums::agreed($this->lines), $this->lines ? null : Text::plain($this->what), Text::plain($this->amount_reason), Text::plain($this->days_reason)]);
    }

    /** The contract may be put right later on: a sum with VAT is another one than the same sum without it. */
    public function isTaxedAs(Contract $contract): bool
    {
        return BigDecimal::of($this->amount)->isZero() || $this->vat === $contract->vat;
    }

    public function isLike(self $other): bool
    {
        return $this->mark() === $other->mark();
    }

    /** Who has answered, and when: the one who has signed the paper, or the representative in the cabinet. */
    public function answeredText(): string
    {
        return $this->isOnPaper() ? "{$this->name}, {$this->dated_on->format('d.m.Y')}, kağız üzərində" : "{$this->user->full_name}, {$this->answered_at->format('d.m.Y H:i')}";
    }
}
