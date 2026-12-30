<?php

namespace App\Support\Change;

use App\Models\Attachment;
use App\Models\Change;
use App\Models\Project;
use App\Models\User;
use App\Support\Notices;
use App\Support\Role;
use Brick\Math\BigDecimal;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * A request to change the contract, from the day when somebody asks for something else until it comes into force, is refused or taken back.
 * Every action reads the request again after the project is locked: the customer, the director and those who count may all press something at the same moment.
 */
class Changes
{
    /** Where there is no contract, there is nothing to change: until then the estimate itself is edited. */
    public const UNSIGNED = 'Əvvəlcə müqaviləni yazın.';

    /**
     * @param  array  $about  what is to be done otherwise, who has asked for it, where, how much of it is done already, and where it was opened from
     * @param  list<array{name: string, content: string}>  $photos  made small already, see App\Support\Photo
     * @param  list<UploadedFile>  $papers
     * @return Change also the one that is known already: the form was sent twice, or a colleague has opened it from the same place
     */
    public function open(Project $project, User $user, array $about, array $photos = [], array $papers = []): Change
    {
        return $project->exclusively(function () use ($project, $user, $about, $photos, $papers) {
            if ($known = Change::firstWhere('form_key', $about['form_key']) ?? self::known($project, [$about['source'] ?? null])->first()) {
                return $known;
            }
            if ($project->contract()->doesntExist()) {
                throw ValidationException::withMessages(['project' => self::UNSIGNED]);
            }
            $change = Change::create([...$about, 'project_id' => $project->id, 'number' => 1 + (int) Change::where('project_id', $project->id)->max('number'), 'user_id' => $user->id])->setRelation('project', $project);
            Attachment::keepAll($photos, $papers, $change, $user, Change::FILES, 'Bir sorğuda');
            self::mustShowWork($change);
            journal("{$change->title()} yazıldı: {$change->what}", $project);
            $this->hand($change, self::counting($project), "{$change->title()}: {$change->what}");

            return $change;
        }, warns: false);
    }

    /**
     * The open request that was written about each of these. Nobody has to write a second one.
     *
     * @param  array<?string>  $sources  see the column in the table of changes
     * @return Collection<string, Change> by source
     */
    public static function known(Project $project, array $sources): Collection
    {
        $sources = array_values(array_unique(array_filter($sources)));

        return $sources === [] ? collect() : Change::open()->where('project_id', $project->id)->whereIn('source', $sources)->get()->toBase()->keyBy('source');
    }

    /**
     * What is still open in each of these projects. Only what is with the director or with the customer has numbers that somebody stands behind, of the others there is a count.
     *
     * @param  list<int>  $projectIds  all of one page
     * @return array<int, object{sum: BigDecimal, days: int, decided: int, asked: int, counting: int}> by project: "decided" and "asked" wait for the director and for the customer. Projects without any are missing
     */
    public static function waiting(array $projectIds): array
    {
        $open = $projectIds === [] ? collect() : Change::open()->whereIntegerInRaw('project_id', $projectIds)->toBase()->get(['id', 'project_id', 'status', 'amount', 'days']);
        $sums = ChangeSums::amounts($open->where('status', '!=', 'counting'));

        return $open->groupBy('project_id')->map(function (Collection $changes) use ($sums) {
            $counted = $changes->where('status', '!=', 'counting');

            return (object) [
                'sum' => $counted->reduce(fn (BigDecimal $sum, object $change) => $sum->plus($sums[$change->id]), BigDecimal::zero()->toScale(2)), 'days' => (int) $counted->sum('days'),
                'decided' => $changes->where('status', 'deciding')->count(), 'asked' => $changes->where('status', 'asked')->count(), 'counting' => $changes->where('status', 'counting')->count(),
            ];
        })->all();
    }

    /** What happens to a request that is there. Most of it changes no warning, and what does says so, see Project::mustWarn(). */
    private function step(Change $change, callable $work): mixed
    {
        return $change->project->exclusively(function () use ($change, $work) {
            $change->refresh();

            return $work();
        }, warns: false);
    }

    /** A colleague was quicker, or the page is an old one. */
    private static function mustBe(Change $change, bool $isAllowed): void
    {
        if (! $isAllowed) {
            throw ValidationException::withMessages(['project' => $change->status === 'approved' ? 'Bu dəyişiklik artıq təsdiqlənib.' : "{$change->title()}, vəziyyəti: “".Change::STATUSES[$change->status].'”. Bunu indi etmək olmaz.']);
        }
    }

    /** What was done without anybody's consent has to be seen by whoever decides on it. */
    private static function mustShowWork(Change $change): void
    {
        if ($change->done_quantity !== null && $change->attachments()->doesntExist()) {
            throw ValidationException::withMessages(['files' => 'Görülən işin fotosunu və ya ölçü sənədini əlavə edin.']);
        }
    }

    /** @param callable $unchanged refuses if somebody else has changed it since the form was opened */
    public function describe(Change $change, User $user, array $about, array $photos, array $papers, callable $unchanged): void
    {
        $this->step($change, function () use ($change, $user, $about, $photos, $papers, $unchanged) {
            self::mustBe($change, $change->canBeDescribedBy($user));
            $unchanged();
            $change->update($about);
            Attachment::keepAll($photos, $papers, $change, $user, Change::FILES, 'Bir sorğuda');
            self::mustShowWork($change);
            if ($change->wasChanged()) {
                journal("{$change->title()} düzəldildi: {$change->what}", $change->project);
            }
        });
    }

    /**
     * @param  list<array{name: string, content: string}>  $photos
     * @param  list<UploadedFile>  $papers
     * @return int how many were new
     */
    public function attach(Change $change, User $user, array $photos, array $papers): int
    {
        return $this->step($change, function () use ($change, $user, $photos, $papers) {
            self::mustBe($change, $change->takesFilesFrom($user));

            return Attachment::keepAll($photos, $papers, $change, $user, Change::FILES, 'Bir sorğuda');
        });
    }

    public function detach(Change $change, User $user, Attachment $file): void
    {
        $this->step($change, function () use ($change, $user, $file) {
            self::mustBe($change, $change->canBeDescribedBy($user));
            if ($file->visible_to_customer) {
                throw ValidationException::withMessages(['files' => 'Bu faylı sifarişçi görüb, ona görə silmək olmaz.']);
            }
            $file->delete();
            self::mustShowWork($change);
        });
    }

    /**
     * Back to those who count. What the customer has agreed to stays there, and holds again if the numbers come out the same.
     *
     * @return bool false if it is with them already: the button was pressed twice
     */
    public function giveBack(Change $change, User $user, string $reason): bool
    {
        return $this->step($change, function () use ($change, $user, $reason) {
            if ($change->isCounting() && $change->counted_at === null && $change->return_reason === $reason) {
                return false;
            }
            self::mustBe($change, $user->editsProjects() && $change->isOpen() && ! ($change->isCounting() && $change->counted_at === null));
            $this->mustWarnIfAsked($change);
            $change->forceFill(['status' => 'counting', 'counted_at' => null, 'return_reason' => $reason])->save();
            journal("{$change->title()} yenidən hesablanır: {$reason}", $change->project);
            $this->hand($change, self::counting($change->project), "{$change->title()} yenidən hesablanmalıdır: {$reason}");

            return true;
        });
    }

    /** @return bool false if it was taken back before: the button was pressed twice */
    public function withdraw(Change $change, User $user, string $reason): bool
    {
        return $this->step($change, function () use ($change, $user, $reason) {
            if ($change->status === 'withdrawn') {
                return false;
            }
            self::mustBe($change, $change->canBeWithdrawnBy($user));
            $this->end($change, $user, 'withdrawn', $reason);

            return true;
        });
    }

    /** It is over, and nothing has changed by it. */
    private function end(Change $change, User $user, string $status, string $reason): void
    {
        $this->mustWarnIfAsked($change);
        $change->forceFill(['status' => $status, 'decided_by' => $user->id, 'decided_at' => now(), 'decide_reason' => $reason])->save();
        $said = "{$change->title()}: ".Change::STATUSES[$status].". Səbəb: {$reason}";
        journal($said, $change->project);
        Notices::settle($change->subject(), 'change');
        Notices::tell('change_result', $change->subject(), $change->project, self::everybody($change->project, [$change->user]), $said);
    }

    /** The representatives of the customer are reminded of what they were sent only as long as an answer is waited for. */
    private function mustWarnIfAsked(Change $change): void
    {
        if ($change->status === 'asked') {
            Project::mustWarn();
        }
    }

    /**
     * In a closed project nobody can decide on anything. Called where it is closed, after everything else there has been told to rest.
     */
    public static function close(Project $project): void
    {
        $open = Change::open()->with('user')->where('project_id', $project->id)->get();
        if ($open->isEmpty()) {
            return;
        }
        $reason = 'Layihə bağlanıb';
        Change::whereKey($open->modelKeys())->update(['status' => 'withdrawn', 'decided_by' => auth()->id(), 'decided_at' => now(), 'decide_reason' => $reason]);
        $said = fn (Change $change) => "{$change->title()}: ".Change::STATUSES['withdrawn'].". Səbəb: {$reason}";
        journal($open->map($said)->implode('; '), $project);
        Notices::tellOf('change_result', $open->mapWithKeys(fn (Change $change) => [$change->subject() => $said($change)])->all(), $project, self::everybody($project, $open->pluck('user')));
    }

    /**
     * Whose turn it is now is told of it, and nobody waits for the step before any more. No sums: the foreman is told as well.
     *
     * @param  iterable<User>  $people
     */
    private function hand(Change $change, iterable $people, string $text): void
    {
        Notices::settle($change->subject(), 'change');
        Notices::tell('change', $change->subject(), $change->project, $people, $text);
    }

    /** @return list<User> whoever counts it, and the manager, who answers for the project. No director stands in for an estimator: such a team has one step less */
    private static function counting(Project $project): array
    {
        return [...$project->hasPerson(Role::Estimator) ? $project->inCharge(Role::Estimator) : [], ...$project->inCharge(Role::Manager)];
    }

    /**
     * Those whose work it is about.
     *
     * @param  iterable<User>  $authors
     * @return list<User>
     */
    private static function everybody(Project $project, iterable $authors): array
    {
        return [...$authors, ...$project->inCharge(Role::Manager), ...$project->loadMissing('members.roles')->members->filter(fn (User $person) => $person->is_active && $person->hasRole(Role::Estimator, Role::Foreman))];
    }
}
