<?php

namespace App\Models;

use App\Support\Role;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * A request to change the contract: what is to be done otherwise, who has asked for it, and what it changes in the estimates, in the sum and in the days.
 * All of that is kept as differences and comes into force as one operation, see App\Support\Change\Changes. Until then nothing counts it in, and afterwards it never changes any more.
 */
class Change extends Model
{
    public const STATUSES = ['counting' => 'Hesablanır', 'deciding' => 'Şirkət rəhbərinin qərarı', 'asked' => 'Sifarişçinin cavabı', 'approved' => 'Təsdiqlənib', 'refused' => 'Rədd edilib', 'withdrawn' => 'Geri götürülüb'];

    /** Nothing is decided yet. */
    public const OPEN = ['counting', 'deciding', 'asked'];

    public const ASKED_BY = ['phone' => 'Sifarişçi, telefonla', 'site' => 'Sifarişçi, obyektdə', 'letter' => 'Sifarişçi, yazılı', 'designer' => 'Layihəçi', 'own' => 'Biz özümüz'];

    /** What the form answers to rules(). */
    public const TEXTS = ['what.required' => 'Nə dəyişir? Bir neçə sözlə yazın.', 'asked_by.required' => 'Bunu kim istəyib? Seçin.', 'asked_by.in' => 'Bunu kim istəyib? Seçin.'];

    /** Photos and papers of one request. */
    public const FILES = 20;

    protected $fillable = ['project_id', 'number', 'what', 'asked_by', 'site_id', 'done_quantity', 'done_unit', 'source', 'user_id', 'form_key'];

    protected $attributes = ['status' => 'counting', 'days' => 0];

    protected function casts(): array
    {
        return ['done_quantity' => 'decimal:4', 'amount' => 'decimal:2', 'days' => 'integer', 'counted_at' => 'datetime', 'decided_at' => 'datetime'];
    }

    /** @return array<string, string> what has to be said about every request, whether it is written on the site or comes from a file */
    public static function rules(): array
    {
        return ['what' => 'required|string|max:1000', 'asked_by' => 'required|in:'.implode(',', array_keys(self::ASKED_BY))];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** Null: it is about the whole project. */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /** Whoever has written it. */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Whoever has approved it, refused it or taken it back. */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(ChangeLine::class)->orderBy('id');
    }

    /** What becomes of works that stand in the schedule already. */
    public function tasks(): HasMany
    {
        return $this->hasMany(ChangeTask::class)->orderBy('id');
    }

    /** What the customer was sent, and what was decided on paper. */
    public function answers(): HasMany
    {
        return $this->hasMany(ChangeAnswer::class)->orderBy('id')->chaperone();
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable')->orderBy('id');
    }

    /** The version of the schedule that it has made. */
    public function scheduleVersion(): BelongsTo
    {
        return $this->belongsTo(ScheduleVersion::class);
    }

    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $query->whereIn('project_id', $user->visibleProjects()->select('projects.id'));
    }

    public function scopeOpen(Builder $query): void
    {
        $query->whereIn('status', self::OPEN);
    }

    /** The customer should have answered by now. Only the sheet that they have got last is waited for. It comes with whoever has opened it. */
    public function scopeUnanswered(Builder $query): void
    {
        $day = ChangeAnswer::select('answer_by')->whereColumn('change_id', 'changes.id')->whereNotNull('sent_at')->latest('id')->limit(1);
        $query->where('status', 'asked')->where($day, '<', today())->orderBy(clone $day)->with(['answers' => fn (HasMany $sheets) => $sheets->select(ChangeAnswer::SHORT), 'answers.viewer']);
    }

    /** What waits for somebody first, and then the newest. */
    public function scopeInOrder(Builder $query): void
    {
        $query->orderByRaw("case when status in ('".implode("', '", self::OPEN)."') then 0 else 1 end")->orderByDesc('number');
    }

    public function title(): string
    {
        return self::called($this->number);
    }

    public static function called(int $number): string
    {
        return "Dəyişiklik № {$number}";
    }

    /** "+3 iş günü" */
    public static function inDays(int $days): string
    {
        return ($days > 0 ? '+' : '')."{$days} iş günü";
    }

    /** "B01 Məktəb binası", or the whole project */
    public function place(): string
    {
        return $this->site ? "{$this->site->code} {$this->site->name}" : 'Bütün layihə';
    }

    public function subject(): string
    {
        return "change:{$this->id}";
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }

    /** Its lines, its sum and its days can be changed. */
    public function isCounting(): bool
    {
        return $this->status === 'counting';
    }

    /** Whoever counts it has finished. In a team without an estimator nobody has to say so, nor where the days alone change. */
    public function isCounted(): bool
    {
        return ! $this->isCounting() || $this->counted_at !== null || $this->isAboutDays() || ! $this->project->hasPerson(Role::Estimator);
    }

    /** It was opened because the schedule ends later than the contract, and neither a line nor a sum is written in it: there is nothing to count, and the days are for the manager. */
    public function isAboutDays(): bool
    {
        // A list of requests has not read their rows.
        $hasLines = fn () => $this->relationLoaded('lines') ? $this->lines->isNotEmpty() : $this->lines()->exists();

        return $this->source === 'schedule' && $this->isCounting() && $this->amount === null && ! $hasLines();
    }

    /** Nobody has written yet how many days they are. */
    public function wantsDays(): bool
    {
        return $this->days === 0 && $this->isAboutDays();
    }

    /** Whose turn it is. Null if it is the customer's, or nobody's any more. A team without an estimator has one step less, and where nobody manages the project the director does. */
    public function turn(): ?Role
    {
        return match (true) {
            $this->status === 'deciding' => Role::Director,
            ! $this->isCounting() => null,
            ! $this->isCounted() => Role::Estimator,
            $this->project->hasPerson(Role::Manager) => Role::Manager,
            default => Role::Director,
        };
    }

    /** The other way round: the requests where turn() is a role of this person, in a team that they belong to. Of a project without a manager that is every director. */
    public function scopeWhereTurnOf(Builder $query, User $user): void
    {
        // As in isAboutDays(). Of a request without a source the database would say neither yes nor no.
        $isAboutDays = fn (Builder $query) => $query->whereNotNull('source')->where('source', 'schedule')->whereNull('amount')->whereDoesntHave('lines');
        $hasEstimator = fn (Builder $project) => $project->whereHas('members', fn (Builder $members) => $members->where('is_active', true)->whereHas('roles', fn (Builder $roles) => $roles->where('role', Role::Estimator->value)));
        $counted = fn (Builder $query) => $query->whereNotNull('counted_at')->orWhere($isAboutDays)->orWhereDoesntHave('project', $hasEstimator);
        $query->where(fn (Builder $query) => $query
            ->when($user->isDirector(), fn (Builder $query) => $query->orWhere('status', 'deciding'))
            ->when($user->hasRole(Role::Estimator), fn (Builder $query) => $query->orWhere(fn (Builder $query) => $query->where('status', 'counting')->whereNot($counted)
                ->whereHas('project.members', fn (Builder $members) => $members->whereKey($user->id))))
            ->when($user->editsProjects(), fn (Builder $query) => $query->orWhere(fn (Builder $query) => $query->where('status', 'counting')->where($counted)
                ->whereHas('project', fn (Builder $projects) => $projects->whereInCharge($user, Role::Manager)))));
    }

    /** What was asked: everybody while it is counted, the foreman only what he has written himself. As long as the customer has got nothing, the manager and the director later on as well. */
    public function canBeDescribedBy(User $user): bool
    {
        return match ($this->status) {
            'counting' => $this->isFor($user),
            'deciding' => $user->editsProjects() && $this->answers->isEmpty(),
            default => false,
        };
    }

    /** The customer had it beside one of the sheets, even if it was closed to them since. */
    public function wasShown(Attachment $file): bool
    {
        return $file->visible_to_customer || $this->answers->contains(fn (ChangeAnswer $sheet) => in_array($file->id, $sheet->files ?? [], true));
    }

    /** More photos and papers may come until it is decided. */
    public function takesFilesFrom(User $user): bool
    {
        return $this->isOpen() && $this->isFor($user);
    }

    private function isFor(User $user): bool
    {
        return $user->countsChanges() || $user->asksChanges() && $this->user_id === $user->id;
    }

    public function canBeWithdrawnBy(User $user): bool
    {
        return $this->isOpen() && ($user->editsProjects() || $this->isCounting() && $user->asksChanges() && $this->user_id === $user->id);
    }

    /** The last one the customer has got. */
    public function lastSheet(): ?ChangeAnswer
    {
        return $this->answers->last(fn (ChangeAnswer $sheet) => $sheet->sent_at !== null);
    }

    /** What the customer has said last, here or on paper. */
    public function lastAnswer(): ?ChangeAnswer
    {
        return $this->answers->last(fn (ChangeAnswer $sheet) => $sheet->answer !== null);
    }
}
