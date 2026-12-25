<?php

namespace App\Models;

use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Query\Builder as Query;

/**
 * One version of a question to the customer: may this product be bought for these positions? All versions of it have one number.
 * Once it is sent, neither the question nor the answer changes any more. Something else takes a new version.
 */
class Approval extends Model
{
    public const STATUSES = ['draft' => 'Qaralama', 'check' => 'Daxili yoxlama', 'sent' => 'Göndərilib', 'approved' => 'Təsdiqlənib', 'refused' => 'Rədd edilib', 'changes' => 'Düzəliş tələb olunur', 'cancelled' => 'Ləğv edilib'];

    /** Nobody outside the company has seen it yet. */
    public const INSIDE = ['draft', 'check'];

    /** What the customer may say, and what stands on the button. */
    public const ANSWERS = ['approved' => 'Təsdiq edirəm', 'changes' => 'Dəyişiklik istəyirəm', 'refused' => 'Rədd edirəm'];

    /** So many products to choose from still fit on the screen of a phone. */
    public const OPTIONS = 5;

    protected $fillable = ['project_id', 'number', 'version', 'status', 'decide_by', 'effect', 'note', 'user_id', 'form_key'];

    protected function casts(): array
    {
        return ['decide_by' => 'date', 'decided_on' => 'date', 'sent_at' => 'datetime', 'seen_at' => 'datetime', 'decided_at' => 'datetime'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(ApprovalItem::class)->orderBy('id');
    }

    /** What the company proposes comes first. */
    public function options(): HasMany
    {
        return $this->hasMany(ApprovalOption::class)->orderBy('id');
    }

    /** The one who has written it. */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by');
    }

    public function viewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'seen_by');
    }

    /** The representative, or whoever has written the answer down from a paper. */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /** The paper that the customer has signed. */
    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable')->orderBy('id');
    }

    /** What nobody has sent is seen only by those who prepare it. The customer finds what was sent in the cabinet. */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $query->whereIn('project_id', $user->visibleProjects()->select('projects.id'))->when(! $user->editsApprovals(), fn (Builder $query) => $query->whereNotNull('sent_at'))
            ->when(! $user->seesApprovals() && ! $user->seesCabinet(), fn (Builder $query) => $query->whereRaw('1 = 0'));
    }

    /** Of every question only its newest version, or the newest of those that the customer has got. */
    public function scopeNewest(Builder $query, bool $sent = false): void
    {
        $query->when($sent, fn (Builder $query) => $query->whereNotNull('sent_at'))->whereNotExists(fn (Query $later) => self::later($later)->when($sent, fn (Query $later) => $later->whereNotNull('later.sent_at')));
    }

    /** What waits for somebody first, and then the newest. */
    public function scopeInOrder(Builder $query): void
    {
        $query->orderByRaw("case status when 'sent' then 0 when 'check' then 1 when 'draft' then 2 when 'changes' then 3 when 'refused' then 3 else 4 end")->orderByRaw("case when status = 'sent' then decide_by end")->orderByDesc('number');
    }

    /** Where the questions stand now: a position is in one of these at most, and whoever wants to ask about it goes on there. What came before an agreement is over even if that was cancelled. */
    public function scopeLiving(Builder $query): void
    {
        $query->where('status', '!=', 'cancelled')->whereNotExists(fn (Query $later) => self::later($later)->where(fn (Query $later) => $later->where('later.status', '!=', 'cancelled')->orWhere('later.answer', 'approved')));
    }

    private static function later(Query $query): Query
    {
        return $query->selectRaw('1')->from('approvals as later')->whereColumn('later.project_id', 'approvals.project_id')->whereColumn('later.number', 'approvals.number')->whereColumn('later.version', '>', 'approvals.version');
    }

    /** @return Collection<int, self> the newest first, itself among them */
    public function versions(): Collection
    {
        return self::where('project_id', $this->project_id)->where('number', $this->number)->orderByDesc('version')->get();
    }

    public function title(): string
    {
        return "Təsdiq sorğusu № {$this->number}".($this->version > 1 ? ", versiya {$this->version}" : '');
    }

    /** The notification of those who have to answer. It leads to the page of the customer, see Notice::url(). */
    public function subject(): string
    {
        return "decision:{$this->project_id}/{$this->id}";
    }

    /** What it is about, in few words: the product that was chosen, or the one that is proposed. */
    public function name(): string
    {
        return $this->product()?->label() ?? '';
    }

    public function product(): ?ApprovalOption
    {
        return $this->options->firstWhere('is_chosen', true) ?? $this->options->first();
    }

    /** All its positions together. They have one unit. */
    public function quantity(): BigDecimal
    {
        return $this->items->reduce(fn (BigDecimal $sum, ApprovalItem $item) => $sum->plus($item->quantity), BigDecimal::zero());
    }

    public function unit(): string
    {
        return $this->items->first()->item()->unit;
    }

    public function amount(): string
    {
        return qty($this->quantity())." {$this->unit()}";
    }

    /** In which buildings: "B01, B02" */
    public function places(): string
    {
        return $this->items->map(fn (ApprovalItem $item) => $item->site->code)->unique()->sort()->implode(', ');
    }

    /** What nobody has sent yet leads nowhere for those who do not prepare it. */
    public function isOpenTo(User $user): bool
    {
        return $user->seesApprovals() && ($this->sent_at !== null || $user->editsApprovals());
    }

    public function isInside(): bool
    {
        return in_array($this->status, self::INSIDE, true);
    }

    public function isWaiting(): bool
    {
        return $this->status === 'sent';
    }

    public function isOverdue(): bool
    {
        return $this->isWaiting() && $this->decide_by->isBefore(today());
    }

    /** What is being checked is changed only by those who check it. */
    public function canBeEditedBy(User $user): bool
    {
        return match ($this->status) {
            'draft' => $user->editsApprovals(),
            'check' => $user->sendsApprovals(),
            default => false,
        };
    }

    public function isOnPaper(): bool
    {
        return $this->decided_name !== null;
    }

    /** Who has decided it, and when: the one who has signed the paper, or the representative in the cabinet. */
    public function decidedText(): string
    {
        return $this->isOnPaper() ? "{$this->decided_name}, {$this->decided_on->format('d.m.Y')}, kağız üzərində" : "{$this->decider->full_name}, {$this->decided_at->format('d.m.Y H:i')}";
    }
}
