<?php

namespace App\Support\Control;

use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Support\Notices;
use App\Support\Role;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

/** Tasks: given out by the director or the manager, done by one person. */
class Tasks
{
    /**
     * Who can be given a task in this project, or in one of these: its team and the directors, who see every project.
     *
     * @param  string  $right  what the person must be allowed to do, see User
     * @return Collection<int, User>
     */
    public static function people(Project|iterable $projects, string $right = 'seesTasks'): Collection
    {
        return User::with('roles')->where('is_active', true)->orderBy('full_name')
            ->where(fn (Builder $query) => $query->whereHas('memberProjects', fn (Builder $query) => $query->whereKey(collect($projects instanceof Project ? [$projects] : $projects)->pluck('id')))->orWhereHas('roles', fn (Builder $query) => $query->where('role', Role::Director->value)))
            ->get()->filter(fn (User $user) => $user->$right())->values();
    }

    /** @param array{site_id: int, title: string, comment: ?string, assignee_id: int, due_on: string, form_key: string} $data */
    public function give(Project $project, User $user, array $data): Task
    {
        return $project->exclusively(function () use ($project, $user, $data) {
            if ($known = Task::firstWhere('form_key', $data['form_key'])) {
                return $known;
            }
            $task = Task::create([...$data, 'project_id' => $project->id, 'user_id' => $user->id]);
            journal("Tapşırıq verildi: {$task->title}. {$task->assignee->full_name}, {$task->due_on->format('d.m.Y')}", $project);
            $this->tell($task);

            return $task;
        }, warns: false);
    }

    private function tell(Task $task, string $day = 'Son tarix'): void
    {
        Notices::tell('task', "task:{$task->id}", $task->project, [$task->assignee], "{$task->title}. {$day}: {$task->due_on->format('d.m.Y')}");
    }

    /** @param callable $unchanged refuses if someone else has saved this task in the meantime */
    public function change(Task $task, array $data, callable $unchanged): void
    {
        $this->open($task, function () use ($task, $data, $unchanged) {
            $unchanged();
            $before = $task->replicate();
            $task->update($data);
            if (! $task->wasChanged()) {
                return;
            }
            $task->unsetRelation('assignee');
            journal("Tapşırıq dəyişdirildi: {$task->title}. {$task->assignee->full_name}, {$task->due_on->format('d.m.Y')}", $task->project);
            if ($before->assignee_id !== $task->assignee_id) {
                // The one who had it before has nothing to do with it any more.
                Notices::settle("task:{$task->id}");
                $task->status = 'new';
                $task->save();
                $this->tell($task);
            } elseif ($before->title !== $task->title || ! $before->due_on->equalTo($task->due_on)) {
                $this->tell($task, $before->due_on->equalTo($task->due_on) ? 'Son tarix' : 'Yeni son tarix');
            }
        });
    }

    /** What is done or cancelled does not change until it is opened again. */
    private function open(Task $task, callable $work): void
    {
        $task->project->exclusively(function () use ($task, $work) {
            if (! $task->refresh()->isOpen()) {
                throw ValidationException::withMessages(['project' => 'Bu tapşırıq artıq bağlanıb.']);
            }
            $work();
        }, warns: false);
    }

    /** The task may have been given to somebody else while the page was open. */
    private static function mustBeOurs(Task $task, User $user): void
    {
        if (! $task->canBeMovedBy($user)) {
            throw ValidationException::withMessages(['project' => 'Bu tapşırıq artıq başqa əməkdaşa verilib.']);
        }
    }

    /** Pressing the button twice changes nothing. */
    public function start(Task $task, User $user): void
    {
        $this->open($task, function () use ($task, $user) {
            self::mustBeOurs($task, $user);
            $task->status = 'working';
            $task->save();
            Notices::settle("task:{$task->id}");
        });
    }

    /** @return bool false if it was done before and this answer has not been written down */
    public function finish(Task $task, User $user, ?string $answer): bool
    {
        return $task->project->exclusively(function () use ($task, $user, $answer) {
            self::mustBeOurs($task->refresh(), $user);
            if ($task->status === 'done') {
                return $answer === null || $answer === $task->answer;
            }
            if (! $task->isOpen()) {
                throw ValidationException::withMessages(['project' => 'Bu tapşırıq ləğv edilib.']);
            }
            $task->forceFill(['status' => 'done', 'done_at' => now(), 'answer' => $answer])->save();
            Notices::settle("task:{$task->id}");
            journal("Tapşırıq yerinə yetirildi: {$task->title}", $task->project);

            return true;
        }, warns: false);
    }

    /**
     * It turned out not to be done after all.
     *
     * @param  callable  $unchanged  refuses if somebody else has changed this task since the question was asked
     */
    public function reopen(Task $task, string $reason, callable $unchanged): void
    {
        $task->project->exclusively(function () use ($task, $reason, $unchanged) {
            if ($task->refresh()->status !== 'done') {
                throw ValidationException::withMessages(['project' => 'Yalnız yerinə yetirilmiş tapşırığı yenidən açmaq olar.']);
            }
            $unchanged();
            // Nobody has cancelled a task that is open, so the reason of a cancelling has room for this one.
            $task->forceFill(['status' => 'new', 'done_at' => null, 'answer' => null, 'cancel_reason' => $reason])->save();
            journal("Tapşırıq yenidən açıldı: {$task->title}. Səbəb: {$reason}", $task->project);
            Notices::tell('task', "task:{$task->id}", $task->project, [$task->assignee], "{$task->title}. Yenidən açılıb: {$reason}");
        }, warns: false);
    }

    /** @param callable $unchanged refuses if somebody else has changed this task since the question was asked */
    public function cancel(Task $task, string $reason, callable $unchanged): void
    {
        $this->open($task, function () use ($task, $reason, $unchanged) {
            $unchanged();
            $task->forceFill(['status' => 'cancelled', 'cancel_reason' => $reason])->save();
            Notices::settle("task:{$task->id}");
            journal("Tapşırıq ləğv edildi: {$task->title}. Səbəb: {$reason}", $task->project);
        });
    }
}
