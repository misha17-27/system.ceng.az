<?php

namespace App\Support\Control;

use App\Models\Approval;
use App\Models\DailyReport;
use App\Models\MaterialRequest;
use App\Models\Preparation;
use App\Models\Project;
use App\Models\ScheduleTask;
use App\Models\Task;
use App\Models\User;
use App\Support\Role;
use App\Support\Schedule\Schedule;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** How people work: what is late now, and what each of them did in a period. No marks are given. The manager sees only the own projects. */
class Control
{
    /** A request waits too long after this many days. */
    public const WAITING = 2;

    /** Everybody who does some of the work in the projects this person sees. */
    private static function people(User $viewer): Builder
    {
        return User::with('roles')->orderBy('full_name')
            ->whereHas('roles', fn (Builder $query) => $query->whereNotIn('role', [Role::Admin->value, Role::Customer->value]))
            ->when(! $viewer->isDirector(), fn (Builder $query) => $query->whereHas('memberProjects', fn (Builder $query) => $query->whereIn('projects.id', $viewer->visibleProjects()->select('projects.id'))));
    }

    /**
     * The manager is asked about people who have a report to write in the projects the manager sees, and not about their other work.
     *
     * @return array{int, Collection<int, User>} how many had to write a report for that day, and who of them has not
     */
    public static function reportsOn(User $viewer, string $day): array
    {
        $people = self::people($viewer)->where('is_active', true)->with(['memberProjects' => fn ($query) => $query->where('status', 'active')->whereIn('projects.id', $viewer->visibleProjects()->select('projects.id'))])->findMany(array_keys(Duties::days($day, $day)))->toBase()
            ->filter(fn (User $person) => $viewer->isDirector() || $person->memberProjects->isNotEmpty());

        return [$people->count(), $people->whereNotIn('id', array_keys(Duties::handedIn($day, $day)))->values()];
    }

    /** @return Collection<int, Task> */
    public static function lateTasks(User $viewer): Collection
    {
        return Task::visibleTo($viewer)->late()->with(['project', 'site', 'assignee'])->orderBy('due_on')->orderBy('id')->get()->toBase();
    }

    /** @return Collection<int, Preparation> what should have been ready on the site already */
    public static function latePreparations(User $viewer): Collection
    {
        return Preparation::visibleTo($viewer)->late()->with(['project', 'responsible'])->orderBy('planned_on')->orderBy('id')->get()->toBase();
    }

    /**
     * What nobody will do until it is given to somebody else: whoever had to do it has left.
     *
     * @param  Builder  $people  who has left
     * @param  Builder  $projects  where
     * @return Collection<int, object{kind: string, title: string, person: User, project: Project, until: CarbonInterface, url: string}>
     */
    public static function abandoned(Builder $people, Builder $projects): Collection
    {
        $of = fn (Builder $works, string $person) => $works->whereIn("{$person}_id", $people->select('users.id'))->whereIn('project_id', $projects->select('projects.id'))->with(['project', $person])->orderBy('id')->get()->toBase();
        $row = fn (string $kind, string $form, Task|Preparation|ScheduleTask $work, User $person, CarbonInterface $until) => (object) ['kind' => $kind, 'title' => $work instanceof ScheduleTask ? "{$work->title} ({$work->line->code()})" : $work->title, 'person' => $person, 'project' => $work->project, 'until' => $until, 'url' => route($form, $work->id)];
        $planned = ScheduleTask::present()->where('is_leaving', false)->whereHas('project', fn (Builder $query) => $query->whereIn('status', ['preparing', 'active']));

        return $of(Task::open(), 'assignee')->map(fn (Task $task) => $row('tapşırıq', 'tasks.edit', $task, $task->assignee, $task->due_on))
            ->concat($of(Preparation::open(), 'responsible')->map(fn (Preparation $work) => $row('hazırlıq işi', 'preparations.edit', $work, $work->responsible, $work->planned_on)))
            ->concat($of($planned, 'responsible')->groupBy('project_id')->flatMap(self::unfinished(...))->map(fn (ScheduleTask $task) => $row('qrafik işi', 'schedule.edit', $task, $task->responsible, $task->wanted('ends_on'))));
    }

    /** How much of them is done stands in the reports about their lines. The rest of the schedule is not counted for that. @param Collection<int, ScheduleTask> $tasks of one project */
    private static function unfinished(Collection $tasks): Collection
    {
        $schedule = new Schedule($tasks->first()->project, $tasks->pluck('estimate_line_id')->unique()->all());

        // What waits to be approved is not in the plan yet and waits for its person all the same.
        return $schedule->tasks->only($tasks->pluck('id')->all())->filter(fn (ScheduleTask $task) => $schedule->works->get($task->id)?->isOpen() ?? ! $task->line->isRemoved());
    }

    /** @return Collection<int, Schedule> of the projects where some work does not go by its plan */
    public static function lateSchedules(User $viewer): Collection
    {
        return $viewer->visibleProjects()->whereIn('status', ['preparing', 'active'])->whereIn('projects.id', ScheduleTask::present()->select('project_id'))->orderBy('code')->get()->toBase()
            ->map(fn (Project $project) => new Schedule($project))->filter(fn (Schedule $schedule) => $schedule->late()->isNotEmpty())->values();
    }

    /** @return Collection<int, Approval> what the customer should have answered already. Somebody has to ask them by phone */
    public static function lateApprovals(User $viewer): Collection
    {
        return Approval::visibleTo($viewer)->with(['project', 'options', 'viewer'])->where('status', 'sent')->where('decide_by', '<', today())->whereHas('project', fn (Builder $query) => $query->where('status', '!=', 'closed'))
            ->orderBy('decide_by')->orderBy('id')->get()->toBase();
    }

    /** @return Collection<int, MaterialRequest> sent more than two days ago, and the buyer has not decided about all of it */
    public static function waitingRequests(User $viewer): Collection
    {
        return MaterialRequest::visibleTo($viewer)->with(['project', 'user'])->whereIn('status', MaterialRequest::OPEN)->where('sent_at', '<', now()->subDays(self::WAITING))
            ->whereHas('lines', fn (Builder $query) => $query->where('status', 'waiting'))->whereHas('project', fn (Builder $query) => $query->where('status', '!=', 'closed'))
            ->orderBy('sent_at')->orderBy('id')->get()->toBase();
    }

    /** @return Collection<int, DailyReport> sent back to their authors and not sent again */
    public static function returnedReports(User $viewer): Collection
    {
        return DailyReport::visibleTo($viewer)->with(['project', 'site', 'user'])->where('status', 'returned')->whereHas('project', fn (Builder $query) => $query->where('status', '!=', 'closed'))
            ->orderBy('work_date')->orderBy('id')->get()->toBase();
    }

    /**
     * The table shows how many, a person's own page shows which.
     *
     * @return Collection<int, object{person: User, expected: int, missing: list<string>, inTime: Collection<int, Task>, late: Collection<int, Task>, returned: Collection<int, DailyReport>}>
     */
    public static function work(User $viewer, string $from, string $to, ?int $personId = null): Collection
    {
        [$expected, $handedIn] = [Duties::days($from, $to), Duties::handedIn($from, $to)];
        $within = fn (string $day) => $day >= $from && $day <= $to;
        $tasks = Task::visibleTo($viewer)->with(['project', 'site'])->where('status', '!=', 'cancelled')->when($personId, fn (Builder $query) => $query->where('assignee_id', $personId))
            ->where(fn (Builder $query) => $query->where('due_on', '>=', $from)->orWhere('done_at', '>=', $from))->orderBy('due_on')->orderBy('id')->get()->toBase();
        // Done in time on the day it was done, late on the day that was the last one.
        $inTime = $tasks->filter(fn (Task $task) => $task->isDoneInTime() && $within($task->day('done_at')))->groupBy('assignee_id');
        $late = $tasks->filter(fn (Task $task) => $within($task->day('due_on')) && ($task->status === 'done' ? ! $task->isDoneInTime() : $task->state() === 'late' && ! $task->project->isClosed()))->groupBy('assignee_id');
        $returned = DailyReport::visibleTo($viewer)->with(['project', 'site'])->whereNotNull('return_reason')->where('work_date', '>=', $from)->where('work_date', '<', day_after($to))
            ->when($personId, fn (Builder $query) => $query->where('user_id', $personId))->orderBy('work_date')->orderBy('id')->get()->toBase()->groupBy('user_id');

        return self::people($viewer)->when($personId, fn (Builder $query) => $query->whereKey($personId))->get()->toBase()
            ->map(function (User $person) use ($expected, $handedIn, $inTime, $late, $returned) {
                $days = $expected[$person->id] ?? [];

                return (object) [
                    'person' => $person, 'expected' => count($days), 'missing' => array_values(array_diff($days, $handedIn[$person->id] ?? [])),
                    'inTime' => $inTime->get($person->id, collect()), 'late' => $late->get($person->id, collect()), 'returned' => $returned->get($person->id, collect()),
                ];
            })
            // Whoever has left is shown only as long as there is something to show.
            ->filter(fn (object $row) => $row->person->is_active || $row->expected || $row->inTime->isNotEmpty() || $row->late->isNotEmpty() || $row->returned->isNotEmpty())->values();
    }
}
