<?php

namespace App\Http\Controllers;

use App\Models\Approval;
use App\Models\Customer;
use App\Models\DailyReport;
use App\Models\LogEntry;
use App\Models\Preparation;
use App\Models\Project;
use App\Models\ScheduleTask;
use App\Models\SiteVisit;
use App\Models\Task;
use App\Support\Approval\Clearance;
use App\Support\Control\Duties;
use App\Support\Drawing\DrawingCheck;
use App\Support\Estimate\Totals;
use App\Support\Money\ProjectMoney;
use App\Support\Notices;
use App\Support\Report\Progress;
use App\Support\Schedule\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ProjectController extends Controller
{
    public function index(Request $request)
    {
        if ($request->user()->isOutsider()) {
            return app(CabinetController::class)->index($request);
        }
        $projects = $request->user()->visibleProjects()->with(['customer', 'estimates' => fn ($query) => $query->withCount('lines')])->orderByDesc('id')->simplePaginate(self::PAGE, pageName: 'sehife');
        // Adding up every line of every project takes time, so it is done only for those who see the sums.
        $parts = $request->user()->seesSale() ? Totals::parts($projects->modelKeys())->groupBy('project_id') : collect();

        return view('projects.index', ['projects' => $projects, 'cards' => $projects->map(fn (Project $project) => [
            'project' => $project, 'count' => $project->estimates->sum('lines_count'), 'total' => Totals::sum($parts->get($project->id, [])),
        ])]);
    }

    public function show(Request $request, int $id)
    {
        if ($request->user()->isOutsider()) {
            return app(CabinetController::class)->show($request, $id);
        }
        $project = $request->user()->visibleProjects()->with(['customer', 'members.roles', 'sites', 'estimates', 'tender', 'contract'])->findOrFail($id);
        $parts = Totals::parts([$id]);
        $total = Totals::sum($parts);

        return view('projects.show', [
            'project' => $project,
            'total' => $total,
            'progress' => new Progress($project, $total),
            'money' => $request->user()->seesCash() ? new ProjectMoney($project) : null,
            'late' => $request->user()->seesTasks() ? Task::where('project_id', $id)->late()->count() : 0,
            // In a closed project nothing is waited for any more.
            'preparations' => $request->user()->seesPreparations() && ! $project->isClosed() ? Preparation::where('project_id', $id)->get()->countBy(fn (Preparation $work) => $work->state()) : collect(),
            'visited' => $request->user()->seesPreparations() ? SiteVisit::where('project_id', $id)->orderByDesc('dated_on')->first() : null,
            'schedule' => $request->user()->seesSchedule() && ScheduleTask::present()->where('project_id', $id)->exists() ? new Schedule($project) : null,
            'approvals' => $request->user()->seesApprovals() ? ['waiting' => Approval::where('project_id', $id)->where('status', 'sent')->count(), 'lacking' => $request->user()->editsApprovals() && ! $project->isClosed() ? Clearance::lacking($project)->count() : 0] : null,
            // Whoever sees the profit is told what it does not have.
            'check' => $request->user()->checksDrawings() || $request->user()->seesCosts() ? DrawingCheck::of($project) : null,
            'waiting' => $request->user()->approvesReports() ? DailyReport::where('project_id', $id)->where('status', 'sent')->count() : 0,
            'estimates' => $project->estimates->map(fn ($estimate) => ['estimate' => $estimate, 'total' => Totals::sum($parts->where('estimate_id', $estimate->id))]),
            'sites' => $project->sites->map(fn ($site) => ['site' => $site, 'total' => Totals::sum($parts->where('site_id', $site->id))]),
        ]);
    }

    public function create()
    {
        if (Customer::doesntExist()) {
            return redirect()->route('customers.create')->with('warning', 'Əvvəlcə sifarişçini əlavə edin.');
        }

        return $this->form(new Project);
    }

    public function edit(Request $request, int $id)
    {
        return $this->form($request->user()->visibleProjects()->findOrFail($id));
    }

    private function form(Project $project)
    {
        return view('projects.form', ['project' => $project, 'customers' => Customer::orderBy('name')->pluck('name', 'id')]);
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'name' => 'required|string|max:200',
            'customer_id' => 'required|integer|exists:customers,id',
            'address' => 'nullable|string|max:250',
            'status' => ['required', Rule::in(array_keys(Project::STATUSES))],
            'starts_on' => 'nullable|date_format:Y-m-d',
            'ends_on' => ['nullable', 'date_format:Y-m-d', $request->filled('starts_on') ? 'after_or_equal:starts_on' : ''],
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        $project = DB::transaction(function () use ($data, $request) {
            $project = Project::create($data);
            $project->members()->attach($request->user());
            Duties::sync();
            journal('Layihə yaradıldı', $project);

            return $project;
        });

        return redirect()->route('projects.show', $project->id)->with('success', 'Layihə yaradıldı.');
    }

    public function update(Request $request, int $id)
    {
        $project = $request->user()->visibleProjects()->findOrFail($id);
        $data = $this->validated($request);
        DB::transaction(function () use ($project, $data) {
            $project->update($data);
            Duties::sync();
            if ($project->wasChanged('status')) {
                Notices::warnings($project);
                Notices::surplus($project);
            }
            journal('Layihə dəyişdirildi', $project);
        });

        return redirect()->route('projects.show', $id)->with('success', 'Layihə saxlanıldı.');
    }

    public function createSite(Request $request, int $id)
    {
        return view('projects.site', ['project' => $this->project($request, $id, tenders: true)]);
    }

    public function storeSite(Request $request, int $id)
    {
        $project = $this->project($request, $id, tenders: true);
        $request->merge(['code' => mb_strtoupper(trim((string) $request->input('code')))]);
        $site = $project->sites()->create($request->validate([
            'code' => ['required', 'string', 'max:12', 'regex:/^[A-Z0-9.-]+$/', Rule::unique('sites')->where('project_id', $project->id)],
            'name' => 'required|string|max:150',
        ]));
        journal("Bina əlavə edildi: {$site->code}", $project);

        return redirect()->to($project->url())->with('success', "{$site->code} əlavə edildi.");
    }

    public function journal()
    {
        return view('journal', ['entries' => LogEntry::with(['user', 'project'])->orderByDesc('id')->simplePaginate(self::PAGE, pageName: 'sehife')]);
    }
}
