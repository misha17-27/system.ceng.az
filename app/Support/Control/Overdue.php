<?php

namespace App\Support\Control;

use App\Models\Approval;
use App\Models\Change;
use App\Models\Preparation;
use App\Models\Project;
use App\Models\PurchaseOrder;
use App\Models\ScheduleTask;
use App\Models\Task;
use Illuminate\Support\Collection;

/** What people, suppliers and customers should have done by now. It is read for all projects of a page at once, however many there are. */
class Overdue
{
    /** @var array<string, Collection<int, Collection>> by kind and project */
    private array $found = [];

    /** @param list<int> $projectIds */
    public function __construct(private readonly array $projectIds) {}

    /** @return Collection<int, Task> the first day first, as all of these */
    public function tasks(Project $project): Collection
    {
        return $this->of($project, 'tasks', fn () => Task::late()->with('assignee')->orderBy('due_on'));
    }

    /** @return Collection<int, Preparation> */
    public function preparations(Project $project): Collection
    {
        return $this->of($project, 'preparations', fn () => Preparation::late()->with('responsible')->orderBy('planned_on'));
    }

    /** @return Collection<int, Approval> what the customer should have answered */
    public function approvals(Project $project): Collection
    {
        return $this->of($project, 'approvals', fn () => Approval::where('status', 'sent')->where('decide_by', '<', today())->with('options')->orderBy('decide_by'));
    }

    /** @return Collection<int, Change> of which the customer should have said whether the contract may change */
    public function changes(Project $project): Collection
    {
        return $this->of($project, 'changes', fn () => Change::unanswered());
    }

    /** @return Collection<int, PurchaseOrder> what the supplier should have brought */
    public function orders(Project $project): Collection
    {
        return $this->of($project, 'orders', fn () => PurchaseOrder::whereIn('status', PurchaseOrder::OPEN)->whereDate('expected_on', '<', today())->with('supplier')->orderBy('expected_on'));
    }

    /** @return Collection<int, ScheduleTask> all its works. Which of them are late only the schedule can say, and many projects have none */
    public function works(Project $project): Collection
    {
        return $this->of($project, 'works', fn () => ScheduleTask::present()->with('responsible'));
    }

    private function of(Project $project, string $kind, callable $query): Collection
    {
        $this->found[$kind] ??= $query()->whereIntegerInRaw('project_id', $this->projectIds)->orderBy('id')->get()->toBase()->groupBy('project_id');

        return $this->found[$kind]->get($project->id, collect());
    }
}
