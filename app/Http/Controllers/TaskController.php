<?php

namespace App\Http\Controllers;

use App\Models\Preparation;
use App\Models\Project;
use App\Models\Site;
use App\Models\Task;
use App\Support\Control\Tasks;
use App\Support\Control\Waiting;
use App\Support\Notices;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TaskController extends Controller
{
    public function __construct(private Tasks $tasks) {}

    public function index(Request $request)
    {
        $user = $request->user();
        $projects = $user->visibleProjects()->orderByDesc('id')->get();
        $chosen = $projects->find((int) $this->word($request, 'layihe'));
        $list = fn (string $page) => fn ($query) => $query->with(['project', 'site', 'assignee'])->when($chosen, fn ($query) => $query->where('project_id', $chosen->id))
            ->simplePaginate(self::PAGE, pageName: $page)->withQueryString()->fragment($page);

        return view('tasks.index', [
            'projects' => $projects, 'chosen' => $chosen, 'waiting' => Waiting::of($user, $chosen),
            'mine' => $list('menim')(Task::visibleTo($user)->open()->where('assignee_id', $user->id)->orderBy('due_on')->orderBy('id')),
            'works' => Preparation::visibleTo($user)->open()->with(['project', 'responsible'])->where('responsible_id', $user->id)->when($chosen, fn ($query) => $query->where('project_id', $chosen->id))->orderBy('planned_on')->orderBy('id')->get(),
            'others' => $list('basqa')(Task::visibleTo($user)->open()->where('assignee_id', '!=', $user->id)->orderBy('due_on')->orderBy('id')),
            'closed' => $list('bagli')(Task::visibleTo($user)->whereNotIn('id', Task::open()->select('id'))->orderByDesc('updated_at')->orderByDesc('id')),
        ]);
    }

    private function find(Request $request, int $id): Task
    {
        return Task::visibleTo($request->user())->with(['project', 'site', 'assignee', 'user'])->findOrFail($id);
    }

    public function show(Request $request, int $id)
    {
        $task = $this->find($request, $id);
        Notices::seen($request->user(), "task:{$id}");
        $open = ! $task->project->isClosed();

        return view('tasks.show', [
            'task' => $task, 'project' => $task->project,
            'moves' => $open && $task->isOpen() && $task->canBeMovedBy($request->user()),
            'edits' => $open && $request->user()->editsTasks(), 'version' => self::version($task->withoutRelations()),
        ]);
    }

    /** First the project, because the people and the buildings depend on it. */
    public function choose(Request $request)
    {
        $projects = $request->user()->visibleProjects()->where('status', '!=', 'closed')->orderByDesc('id')->get();

        return $projects->count() === 1 ? redirect()->route('tasks.create', $projects->first()->id) : view('tasks.choose', ['projects' => $projects]);
    }

    public function create(Request $request, int $id)
    {
        $project = $this->openProject($request, $id);

        return $this->form($project, new Task(['site_id' => $project->sites->firstWhere('code', Site::GENERAL)->id]));
    }

    public function edit(Request $request, int $id)
    {
        $task = $this->find($request, $id);
        $this->mustBeOpen($task->project);
        if (! $task->isOpen()) {
            return redirect()->route('tasks.show', $id)->with('warning', 'Bu tapşırıq artıq bağlanıb. Dəyişmək üçün onu yenidən açın.');
        }

        return $this->form($task->project, $task);
    }

    private function form(Project $project, Task $task)
    {
        return view('tasks.form', ['project' => $project, 'task' => $task, 'people' => Tasks::people($project), 'version' => self::version($task->withoutRelations())]);
    }

    private function validated(Request $request, Project $project, ?Task $task = null): array
    {
        // A day that has already passed may stay as it is, but nobody sets a new one in the past.
        $day = $task && $request->input('due_on') === $task->due_on->format('Y-m-d') ? '' : '|after_or_equal:today';

        return $request->validate([
            'title' => 'required|string|max:200',
            'site_id' => ['required', 'integer', Rule::exists('sites', 'id')->where('project_id', $project->id)],
            'assignee_id' => ['required', 'integer', Rule::in(Tasks::people($project)->modelKeys())],
            'due_on' => 'required|'.self::DAY.$day,
            'comment' => 'nullable|string|max:1000',
        ], [
            'title.required' => 'Nə etmək lazımdır? Yazın.', 'assignee_id.required' => 'Kim edəcək? Əməkdaşı seçin.', 'assignee_id.in' => 'Bu əməkdaş layihədə deyil. Siyahıdan başqasını seçin.',
            'due_on.required' => 'Son tarixi yazın.', 'due_on.after_or_equal' => 'Son tarix bugündən əvvəl ola bilməz.',
        ]);
    }

    public function store(Request $request, int $id)
    {
        $project = $this->openProject($request, $id);
        $data = [...$this->validated($request, $project), ...$request->validate(['form_key' => 'required|uuid'])];
        $task = $this->tasks->give($project, $request->user(), $data);

        return redirect()->route('tasks.show', $task->id)->with(...($task->wasRecentlyCreated ? ['success', "Tapşırıq verildi: {$task->assignee->full_name}."] : ['warning', 'Bu tapşırıq artıq yazılıb, təkrar yazılmadı.']));
    }

    public function update(Request $request, int $id)
    {
        $task = $this->find($request, $id);
        $this->mustBeOpen($task->project);
        $data = $this->validated($request, $task->project, $task);
        $this->tasks->change($task, $data, fn () => $this->guardVersion($request, $task->withoutRelations(), $data));

        return redirect()->route('tasks.show', $id)->with('success', 'Tapşırıq saxlanıldı.');
    }

    /** The one who has to do it says that it is begun or done. */
    public function move(Request $request, int $id)
    {
        $task = $this->find($request, $id);
        if (! $task->canBeMovedBy($request->user())) {
            abort(403);
        }
        $this->mustBeOpen($task->project);
        $data = $request->validate(['action' => 'required|in:start,done', 'answer' => 'nullable|string|max:1000']);
        if ($data['action'] === 'start') {
            $this->tasks->start($task, $request->user());

            return redirect()->route('tasks.show', $id)->with('success', 'Tapşırıq icradadır.');
        }
        $answer = $data['answer'] ?? null;

        return redirect()->route('tasks.show', $id)->with(...($this->tasks->finish($task, $request->user(), $answer)
            ? ['success', 'Tapşırıq yerinə yetirildi.'] : ['warning', "Bu tapşırıq artıq bağlanıb, cavabınız yazılmadı: “{$answer}”"]));
    }

    private function editable(Request $request, int $id): Task
    {
        $task = $this->find($request, $id);
        $this->mustBeOpen($task->project);

        return $task;
    }

    public function reopen(Request $request, int $id)
    {
        $task = $this->editable($request, $id);
        $reason = $this->reason($request, 'ac');
        $this->inBag('ac', fn () => $this->tasks->reopen($task, $reason, fn () => $this->guardAnswer($request, $task)));

        return redirect()->route('tasks.show', $id)->with('success', 'Tapşırıq yenidən açıldı. Son tarixi yoxlayın.');
    }

    public function cancel(Request $request, int $id)
    {
        $task = $this->editable($request, $id);
        $reason = $this->reason($request, 'legv');
        $this->inBag('legv', fn () => $this->tasks->cancel($task, $reason, fn () => $this->guardAnswer($request, $task)));

        return redirect()->route('tasks.show', $id)->with('success', 'Tapşırıq ləğv edildi.');
    }
}
