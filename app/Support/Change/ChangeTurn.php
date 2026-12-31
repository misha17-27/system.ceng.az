<?php

namespace App\Support\Change;

use App\Models\Change;
use App\Models\ChangeAnswer;
use App\Models\User;
use App\Support\Role;

/**
 * Whose turn it is with a request, and the one thing that this person has to do now: that is the orange button of its page. Whoever has none reads who is waited for.
 * What else may be done stands beside it, see may(). Every action asks the same once more inside its lock, see Changes.
 */
class ChangeTurn
{
    public readonly ?Role $role;

    public readonly Change $change;

    public readonly ChangeSums $sums;

    public function __construct(public readonly ChangeCheck $check, private User $user)
    {
        [$this->change, $this->sums, $this->role] = [$check->change, $check->sums, $check->change->turn()];
    }

    /** @return ?string "line", "days", "ready", "forward", "send", "approve", "back" or "mend": something stands in the way, see toMend(). Null: this person has nothing to do with it now */
    public function button(): ?string
    {
        $next = $this->next();
        if (! in_array($next, ['ready', 'forward', 'send', 'approve'], true) || ! $this->missing($next)) {
            return $next;
        }

        // Whoever need not wait for the others does not do their work for them either.
        return $this->isMine() ? 'mend' : null;
    }

    /** Only one role has the turn, but some may do its work as well. */
    private function isMine(): bool
    {
        return $this->role !== null && $this->user->hasRole($this->role);
    }

    /** What this person would press if nothing stood in the way. */
    private function next(): ?string
    {
        $isDirector = $this->user->isDirector();

        return match (true) {
            $this->change->status === 'deciding' => $isDirector ? $this->decision() : null,
            ! $this->change->isCounting() => null,
            $this->change->wantsDays() => $this->user->editsSchedule() ? 'days' : null,
            $this->sums->isEmpty() => $this->user->countsChanges() ? 'line' : null,
            // The director need not wait for the others.
            $isDirector => $this->decision(),
            $this->role === Role::Estimator => $this->user->hasRole(Role::Estimator) ? 'ready' : null,
            default => $this->user->editsProjects() ? 'forward' : null,
        };
    }

    /** First the customer, then the director: the consent alone changes nothing. What has changed under the request has to be counted again before either of them. */
    private function decision(): string
    {
        return match (true) {
            ! $this->change->isCounting() && ($this->sums->isRefused() || $this->check->mustRecount() || array_filter($this->missing('send'), fn (object $one) => ! $this->may($one->what))) => 'back',
            $this->sums->isAgreed() => 'approve',
            default => 'send',
        };
    }

    /**
     * What stands in the way of a step. The works are for whoever leads the project: "Hesab hazırdır" does not wait for them, see Changes::ready().
     *
     * @return list<object{text: string, url: string, right: string, what: string}> see ChangeCheck::problems()
     */
    public function missing(string $step): array
    {
        return array_values(array_filter([...$this->check->touched(), ...$this->check->problems()], fn (object $one) => $step !== 'ready' || $one->right === 'countsChanges'));
    }

    /** Where the button "mend" leads: to the first thing that stands in the way. */
    public function toMend(): string
    {
        return collect($this->missing((string) $this->next()))->firstOrFail(fn (object $one) => $this->may($one->what))->url;
    }

    /** Whether this can be done now by this person, as the orange button or beside it. */
    public function may(string $what): bool
    {
        [$change, $user] = [$this->change, $this->user];
        $isCounted = ! $this->sums->isEmpty() && $change->isCounted();

        return match ($what) {
            'edit' => $change->canBeDescribedBy($user),
            'files' => $change->takesFilesFrom($user),
            'withdraw' => $change->canBeWithdrawnBy($user),
            'line', 'amount' => $change->isCounting() && $user->countsChanges(),
            // The works and what becomes of the material can be put right until the decision, the days of the contract only while it is counted.
            'days' => $change->isOpen() && $user->editsSchedule(),
            'surplus' => $change->isOpen() && $user->countsChanges(),
            // The manager can say it too, when the estimator is away.
            'ready' => $change->isCounting() && ! $change->isCounted() && ! $this->sums->isEmpty() && $user->countsChanges() && ! $user->isDirector(),
            'forward' => $change->isCounting() && $isCounted && $user->editsProjects() && ! $user->isDirector(),
            'back' => $user->editsProjects() && ($change->isCounting() ? $change->counted_at !== null : $change->isOpen()),
            'send' => $this->isDecided() && ! $this->sums->isAgreed(),
            'approve' => $this->isDecided() && $this->sums->isAgreed(),
            'refuse' => $user->isDirector() && in_array($change->status, ['counting', 'deciding'], true),
            // On paper the customer may agree before anything was sent, and the signed sheet may come after everything is in force.
            'paper' => $user->editsProjects() && $this->sums->needsConsent() && ! $this->sums->isUnknown() && ($change->isOpen() ? $isCounted : $change->status === 'approved'),
            // Nobody signs a sum that is not known yet.
            'print' => $user->seesSale() && ! $this->sums->isEmpty() && ! $this->sums->isUnknown(),
            default => false,
        };
    }

    /** The director has something to decide on. */
    private function isDecided(): bool
    {
        return $this->user->isDirector() && in_array($this->change->status, ['counting', 'deciding'], true) && ! $this->sums->isEmpty();
    }

    /** What is waited for, in a sentence or two: to whoever has to do it, and to everybody else. Whoever may do it although somebody else has the turn reads both. */
    public function text(): string
    {
        [$button, $isMine] = [$this->button(), $this->isMine()];
        $decides = $isMine ? 'Qərar sizindir.' : 'Gözləmədən qərar verə bilərsiniz.';

        return match (true) {
            ! $this->change->isOpen() => $this->ending(),
            $this->change->status === 'asked' => $this->asked($this->change->lastSheet()),
            $button === null => $this->others(),
            $button === 'line' => $isMine ? "Növbə sizdədir: müqavilədə nəyin dəyişdiyini yazın.{$this->daysAlone()}" : "{$this->others()} Siz də mövqe əlavə edə bilərsiniz.",
            $button === 'days' => $isMine ? 'Növbə sizdədir: müqavilənin müddəti neçə iş günü dəyişməlidir? Yazın.' : "{$this->others()} Siz də yaza bilərsiniz.",
            default => ($isMine ? '' : "{$this->others()} ").match ($button) {
                'mend' => 'Növbə sizdədir: əvvəlcə aşağıda yazılanları düzəldin.',
                'ready' => 'Növbə sizdədir: hesabı yoxlayın, sonra “Hesab hazırdır” düyməsini basın.',
                'forward' => 'Növbə sizdədir: hesabı yoxlayın və şirkət rəhbərinə göndərin.',
                'send' => $decides.($this->sums->isLessForTheSame() ? ' Məbləğ dəyişmir, amma iş azalır, ona görə əvvəlcə sifarişçi razı olmalıdır.' : ' Müqavilənin məbləği və ya müddəti dəyişir, ona görə əvvəlcə sifarişçi razı olmalıdır.'),
                'back' => $this->sums->isRefused() ? 'Sifarişçi razı deyil. Yenidən hesablayın və ya rədd edin.' : 'Qərar sizindir, amma sorğu hesablanandan sonra vəziyyət dəyişib, səbəbi aşağıda yazılıb. Əvvəlcə onu yenidən hesablayın.',
                'approve' => ($this->sums->needsConsent() ? "Sifarişçi razıdır: {$this->sums->answer()->answeredText()}." : 'Müqavilənin məbləği və müddəti dəyişmir, ona görə sifarişçidən soruşulmur.')." {$decides}",
            },
        };
    }

    private function others(): string
    {
        if ($this->role === Role::Director) {
            // What the customer has said about it may name a price, that they have agreed or not does not.
            $answer = match (true) {
                $this->sums->isRefused() => 'Sifarişçi razı deyil. ',
                $this->sums->needsConsent() && $this->sums->isAgreed() => 'Sifarişçi razıdır. ',
                default => '',
            };

            return "{$answer}Şirkət rəhbərinin qərarı gözlənilir.";
        }
        $names = $this->change->project->loadMissing('members.roles')->members->filter(fn (User $person) => $person->is_active && $person->hasRole($this->role))->pluck('full_name')->implode(', ');

        return match (true) {
            $this->role === Role::Estimator => "Smeta mühəndisi hesablayır: {$names}.{$this->daysAlone()}",
            $this->change->wantsDays() => "Layihə rəhbəri müddəti yazır: {$names}.",
            // Without an estimator the manager counts it as well.
            $this->change->counted_at === null && ! $this->change->isAboutDays() => "Layihə rəhbəri hesablayır: {$names}.",
            default => "Layihə rəhbəri yoxlayır: {$names}.",
        };
    }

    /** Maybe only the last day of the contract changes. Then there is nothing to count, and the days are for whoever leads the project: neither of the two has to wait for the other. */
    private function daysAlone(): string
    {
        if ($this->sums->rows->isNotEmpty() || $this->change->amount !== null) {
            return '';
        }
        $hasManager = $this->change->project->hasPerson(Role::Manager);

        return match (true) {
            $this->user->hasRole($hasManager ? Role::Manager : Role::Director) => match (true) {
                $this->change->days === 0 => ' Yalnız müddət dəyişirsə, “Müddət və işlər” düyməsini basın.',
                $this->may('ready') => ' Yalnız müddət dəyişirsə, “Hesab hazırdır” düyməsini basın.',
                default => '',
            },
            $this->user->hasRole(Role::Estimator) => ' Yalnız müddət dəyişirsə, heç nə yazmayın: onu '.($hasManager ? 'layihə' : 'şirkət').' rəhbəri yazır.',
            default => '',
        };
    }

    private function asked(ChangeAnswer $sheet): string
    {
        if (! $sheet->isOverdue()) {
            return "Sifarişçinin cavabı {$sheet->answer_by->format('d.m.Y')} tarixinə qədər gözlənilir.";
        }

        return "Sifarişçi vaxtında cavab verməyib. Cavab {$sheet->answer_by->format('d.m.Y')} tarixinə qədər gözlənilirdi.".($this->user->editsProjects() ? ' Ona zəng edin: cavabı kağız üzərində və ya mesajla da almaq olar.' : '');
    }

    private function ending(): string
    {
        $who = "{$this->change->decider->full_name}, {$this->change->decided_at->format('d.m.Y H:i')}";
        $why = $this->change->decide_reason ? " Səbəb: {$this->change->decide_reason}" : '';

        return match ($this->change->status) {
            'approved' => "Təsdiqləyib: {$who}. Dəyişiklik qüvvədədir.",
            'refused' => "Rədd edib: {$who}.{$why}",
            'withdrawn' => "Geri götürüb: {$who}.{$why}",
        };
    }
}
