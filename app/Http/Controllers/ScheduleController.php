<?php

namespace App\Http\Controllers;

use App\Models\ScheduleTask;
use App\Models\ScheduleVersion;
use App\Models\Site;
use App\Support\Notices;
use App\Support\Schedule\Gantt;
use App\Support\Schedule\PlannedWork;
use App\Support\Schedule\Planning;
use App\Support\Schedule\Schedule;
use App\Support\Schedule\Warnings;
use App\Support\Schedule\Workdays;
use App\Support\Schedule\WorkMaterial;
use App\Support\Text;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/** The schedule of a project: a list, a calendar, a chart, what has to be bought for it, and its approval. */
class ScheduleController extends Controller
{
    /** Address => name. */
    public const VIEWS = ['siyahi' => 'Siyahı', 'teqvim' => 'Təqvim', 'diaqram' => 'Diaqram', 'materiallar' => 'Materiallar'];

    /** How many works the list and the chart show at a time. */
    private const SHOWN = 100;

    /** How many warnings stand above the list. */
    private const FIRST = 10;

    public function __construct(private Planning $planning) {}

    public function index(Request $request, int $id)
    {
        $project = $this->project($request, $id);
        $view = $this->word($request, 'gorunus');
        $view = isset(self::VIEWS[$view]) ? $view : 'siyahi';
        Notices::seen($request->user(), $view === 'materiallar' ? "materials:{$id}" : "schedule:{$id}");
        $schedule = new Schedule($project);
        $edits = $request->user()->editsSchedule() && ! $project->isClosed();
        // The buildings that the plan is about, and the one that is asked for.
        $sites = $schedule->works->map(fn (PlannedWork $work) => $work->task->line->site)->unique('id')->sortBy('code');
        $site = $sites->firstWhere('code', '===', $this->word($request, 'bina'));

        return view('schedule.index', [
            'project' => $project, 'schedule' => $schedule, 'view' => $view, 'edits' => $edits, 'changed' => $schedule->changed()->count(), 'problems' => $edits ? Planning::problems($schedule) : [], 'sites' => $sites, 'site' => $site,
            ...$schedule->tasks->isEmpty() ? [] : match ($view) {
                'siyahi' => $this->list($request, $schedule),
                'teqvim' => $this->calendar($request, $schedule->works->filter(fn (PlannedWork $work) => self::isIn($site, $work))),
                'diaqram' => ['chart' => new Gantt($schedule), 'works' => $this->paged($schedule->works->values(), size: self::SHOWN)],
                'materiallar' => ['needs' => $this->paged($schedule->materials()->filter(fn (WorkMaterial $need) => self::isIn($site, $need->work)), size: self::SHOWN), 'asks' => $request->user()->editsRequests() && ! $project->isClosed()],
            },
        ]);
    }

    private static function isIn(?Site $site, PlannedWork $work): bool
    {
        return $site === null || $work->task->line->site_id === $site->id;
    }

    private function list(Request $request, Schedule $schedule): array
    {
        $filter = array_filter(['q' => $this->word($request, 'q'), 'bina' => $this->word($request, 'bina'), 'natamam' => $this->word($request, 'natamam')]);
        $words = Text::words($filter['q'] ?? '');
        $tasks = $schedule->tasks->filter(fn (ScheduleTask $task) => (! isset($filter['bina']) || $task->line->site->code === $filter['bina'])
            && (! isset($filter['natamam']) || $schedule->works->get($task->id)?->isLate())
            && self::says("{$task->title} {$task->line->code()} {$task->line->name} {$task->executor} {$task->responsible->full_name}", $words));
        $warnings = Warnings::of($schedule->project, $schedule);
        $all = collect([...$warnings->works()->where('isProblem', true), ...$warnings->purchases(), ...$warnings->delays()]);

        return [
            'filter' => $filter, 'warnings' => $filter ? collect() : $all->take(self::FIRST), 'left' => max(0, $all->count() - self::FIRST),
            'tasks' => $this->paged($tasks->sortBy(fn (ScheduleTask $task) => [$task->line->site->code, $task->wantedDay('starts_on'), $task->id])->values(), size: self::SHOWN),
        ];
    }

    /** @param list<string> $words */
    private static function says(string $text, array $words): bool
    {
        $text = Text::fold($text);

        return collect($words)->every(fn (string $word) => str_contains($text, $word));
    }

    /**
     * One month: what goes on on each of its days by the plan in force.
     *
     * @param  Collection<int, PlannedWork>  $works
     */
    private function calendar(Request $request, Collection $works): array
    {
        $month = preg_match('/^20\d\d-(0[1-9]|1[0-2])$/', $this->word($request, 'ay')) ? Carbon::parse($this->word($request, 'ay').'-01') : $this->nearest($works);
        [$from, $to] = [Workdays::from($month), Workdays::number($month->copy()->endOfMonth())];
        $works = $works->filter(fn (PlannedWork $work) => ! $work->isGone() && $work->start <= $to && $work->end >= $from);
        $days = [];
        for ($day = $month->copy(); $day->isSameMonth($month); $day->addDay()) {
            $number = Workdays::number($day);
            $days[] = (object) ['date' => $day->copy(), 'isOff' => ! Workdays::isWorkday($day), 'works' => Workdays::isWorkday($day) ? $works->filter(fn ($work) => $work->start <= $number && $work->end >= $number)->values() : collect()];
        }

        return ['month' => $month, 'days' => $days, 'day' => collect($days)->first(fn (object $day) => $day->date->format('Y-m-d') === $this->word($request, 'gun'))];
    }

    /** This month, or the nearest one in which there is some work. */
    private function nearest(Collection $works): Carbon
    {
        [$first, $last] = [$works->min('start'), $works->max('end')];

        return ($first === null ? today() : Workdays::day(max($first, min($last, Workdays::from(today())))))->startOfMonth();
    }

    /** New days for what is late and for what waits for it. They are only written down here. */
    public function prepare(Request $request, int $id)
    {
        $moved = $this->planning->prepare($project = $this->openProject($request, $id));

        return $moved
            ? redirect()->route('schedule.review', $id)->with('success', "{$moved} işin yeni tarixi hazırlandı. Yoxlayın və təsdiqləyin.")
            : redirect()->route('schedule', $id)->with('warning', (new Schedule($project))->delayed()->isEmpty() ? 'Plandan geri qalan iş yoxdur: yeni tarix lazım deyil.' : 'Yeni tarix lazım deyil: təsdiq gözləyən tarixlər gecikməni artıq nəzərə alır.');
    }

    /** What will change if the schedule is approved. */
    public function review(Request $request, int $id)
    {
        $project = $this->openProject($request, $id);
        $schedule = new Schedule($project);
        $changed = $schedule->changed();
        if ($changed->isEmpty()) {
            return redirect()->route('schedule', $id)->with('warning', 'Təsdiq gözləyən dəyişiklik yoxdur.');
        }
        $stays = $schedule->tasks->reject(fn (ScheduleTask $task) => $task->is_leaving || $task->line->isRemoved());

        return view('schedule.review', [
            'project' => $project, 'schedule' => $schedule, 'settled' => $schedule->settled(), 'changed' => $changed->sortBy(fn (ScheduleTask $task) => [$task->wantedDay('starts_on'), $task->id]), 'problems' => Planning::problems($schedule),
            'ends' => $stays->map(fn (ScheduleTask $task) => $task->wanted('ends_on'))->sort()->last(), 'contract' => $project->contract, 'isFirst' => ScheduleVersion::where('project_id', $id)->doesntExist(),
        ]);
    }

    public function approve(Request $request, int $id)
    {
        $project = $this->openProject($request, $id);
        $key = $request->validate(['form_key' => 'required|uuid'])['form_key'];
        // The first approval needs no reason, and neither does the same press once more.
        $isFirst = ScheduleVersion::where('project_id', $id)->where('form_key', '<>', $key)->doesntExist();
        $data = $request->validate(['version' => 'required|string', 'reason' => $isFirst ? 'nullable|string|max:300' : 'required|string|max:300'], ['reason.required' => 'Qrafik niyə dəyişir? Yazın.']);
        $version = $this->planning->approve($project, $request->user(), Text::clean($data['reason'] ?? '') ?: null, $key, $this->unchanged($request));

        return redirect()->route('schedule', $id)->with(...$version->wasRecentlyCreated ? ['success', "Qrafik təsdiqləndi (versiya {$version->number}). Yeni tarixlər indi qüvvədədir."] : ['warning', 'Bu dəyişikliklər artıq təsdiqlənib.']);
    }

    /** Whoever approves has to have seen what is approved. */
    private function unchanged(Request $request): callable
    {
        return function (Schedule $schedule) use ($request) {
            if ($request->input('version') !== $schedule->mark()) {
                throw ValidationException::withMessages(['project' => 'Siz baxarkən qrafik dəyişib. Yeni halına baxın və düyməni yenidən basın.']);
            }
        };
    }

    public function discard(Request $request, int $id)
    {
        $this->planning->discard($this->openProject($request, $id), $this->unchanged($request));

        return redirect()->route('schedule', $id)->with('success', 'Təsdiqlənməmiş dəyişikliklər silindi. Qüvvədə olan plan olduğu kimi qaldı.');
    }

    /** Every version, and what has changed with it. */
    public function versions(Request $request, int $id)
    {
        $project = $this->project($request, $id);

        return view('schedule.versions', ['project' => $project, 'versions' => ScheduleVersion::with('user')->where('project_id', $id)->orderByDesc('number')->simplePaginate(10, pageName: 'sehife')]);
    }
}
