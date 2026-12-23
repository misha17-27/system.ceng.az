<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/** The early stage of a project's card: a state tender or a private order, until the contract is signed. */
class Tender extends Model
{
    public const STATUSES = [
        'new' => 'Yeni', 'checking' => 'Yoxlanılır', 'pricing' => 'Qiymətləndirilir', 'submitted' => 'Təqdim edilib',
        ...self::OUTCOMES,
    ];

    /** Only these are stored. Where the tender stands before that is seen from what has been done. */
    public const OUTCOMES = ['accepted' => 'Qəbul edilib', 'lost' => 'Uduzulub', 'declined' => 'İmtina edilib'];

    protected $fillable = ['project_id', 'number', 'due_on', 'responsible_id', 'representative', 'user_id', 'form_key'];

    protected function casts(): array
    {
        return ['due_on' => 'date', 'decided_on' => 'date', 'responsible_id' => 'integer', 'offer_id' => 'integer'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function responsible(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsible_id');
    }

    /** The version that the customer has accepted. */
    public function offer(): BelongsTo
    {
        return $this->belongsTo(Offer::class);
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable')->orderBy('id');
    }

    /** Why nothing in it can be changed any more; null while it is in work. */
    public function locked(): ?string
    {
        return match (true) {
            $this->outcome === null => null,
            $this->project->isTender() => 'Tenderin nəticəsi artıq yazılıb. Dəyişmək üçün tenderi yenidən açın.',
            default => 'Müqavilə yazılıb. Tender artıq dəyişmir.',
        };
    }

    public function state(): string
    {
        $offer = $this->project->offers->first();

        return $this->outcome ?? match (true) {
            $offer !== null => $offer->submitted_on ? 'submitted' : 'pricing',
            $this->project->estimates->isNotEmpty() => 'checking',
            default => 'new',
        };
    }

    /** A person who has left the team or the job answers for it no more. */
    public function isHeldBy(User $user): bool
    {
        return $user->is_active && $user->seesTenders() && $user->visibleProjects(tenders: true)->whereKey($this->project_id)->exists();
    }

    public function leftName(): string
    {
        $left = $this->daysLeft();

        return match (true) {
            $left === null => '',
            $left < 0 => 'vaxtı keçib',
            $left === 0 => 'bu gün',
            default => "{$left} gün qalıb",
        };
    }

    /** Days left to hand the offer in; nothing once that is done or no longer needed. */
    public function daysLeft(): ?int
    {
        return $this->due_on && ! in_array($this->state(), ['submitted', ...array_keys(self::OUTCOMES)], true) ? (int) today()->diffInDays($this->due_on, false) : null;
    }
}
