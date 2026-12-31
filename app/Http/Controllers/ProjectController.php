<?php

namespace App\Http\Controllers;

use App\Models\Approval;
use App\Models\Attachment;
use App\Models\Customer;
use App\Models\DailyReport;
use App\Models\Deal;
use App\Models\LogEntry;
use App\Models\Preparation;
use App\Models\Project;
use App\Models\ScheduleTask;
use App\Models\Site;
use App\Models\SiteVisit;
use App\Models\Task;
use App\Models\Transfer;
use App\Support\Approval\Clearance;
use App\Support\Change\Changes;
use App\Support\Control\Unfinished;
use App\Support\Drawing\DrawingCheck;
use App\Support\Estimate\Totals;
use App\Support\Labour\Attendance;
use App\Support\Labour\Machines;
use App\Support\Money\ProjectMoney;
use App\Support\Money\Sums;
use App\Support\Projects;
use App\Support\Report\Progress;
use App\Support\Schedule\Schedule;
use App\Support\Summary\Expected;
use App\Support\Summary\Outside;
use App\Support\Text;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ProjectController extends Controller
{
    public function __construct(private Projects $projects) {}

    public function index(Request $request)
    {
        if ($request->user()->isOutsider()) {
            return app(CabinetController::class)->index($request);
        }
        $projects = $request->user()->visibleProjects()->with(['customer', 'estimates' => fn ($query) => $query->withCount('lines')])->orderByDesc('id')->simplePaginate(self::PAGE, pageName: 'sehife');
        // Adding up every line of every project takes time, so it is done only for those who see the sums.
        $parts = $request->user()->seesSale() ? Totals::parts($projects->modelKeys())->groupBy('project_id') : collect();

        return view('projects.index', ['projects' => $projects, 'isFirst' => $projects->isEmpty() && Project::whereNotIn('status', array_keys(Project::TENDERS))->doesntExist(), 'cards' => $projects->map(fn (Project $project) => [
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
        $progress = new Progress($project, $total);
        $schedule = $request->user()->seesSchedule() && ScheduleTask::present()->where('project_id', $id)->exists() ? new Schedule($project) : null;
        // Everybody who may read one of the figures gets what he needs for it, and the page asks for every one of them whether he may.
        $sums = new Sums([$id]);
        $money = $request->user()->seesCash() || $request->user()->seesCosts() ? new ProjectMoney($project, $sums) : null;

        return view('projects.show', [
            'project' => $project,
            'total' => $total,
            'progress' => $progress,
            'planned' => $progress->planned($schedule?->due()),
            'money' => $money,
            'settled' => $request->user()->seesSettlements() ? $sums->settled($id) : null,
            'expected' => $request->user()->seesCosts() ? (new Expected([$id], $sums))->of($project, $money) : null,
            'late' => $request->user()->seesTasks() ? Task::where('project_id', $id)->late()->count() : 0,
            // In a closed project nothing is waited for any more.
            'preparations' => $request->user()->seesPreparations() && ! $project->isClosed() ? Preparation::where('project_id', $id)->get()->countBy(fn (Preparation $work) => $work->state()) : collect(),
            'visited' => $request->user()->seesPreparations() ? SiteVisit::where('project_id', $id)->orderByDesc('dated_on')->first() : null,
            'schedule' => $schedule,
            'approvals' => $request->user()->seesApprovals() ? ['waiting' => $project->isClosed() ? 0 : Approval::where('project_id', $id)->where('status', 'sent')->count(), 'lacking' => $request->user()->editsApprovals() && ! $project->isClosed() ? Clearance::lacking($project)->count() : 0] : null,
            // Whoever sees the profit is told what it does not have.
            'check' => $request->user()->checksDrawings() || $request->user()->seesCosts() ? DrawingCheck::of($project) : null,
            'waiting' => $request->user()->approvesReports() ? DailyReport::where('project_id', $id)->where('status', 'sent')->count() : 0,
            'changes' => $project->contract && $request->user()->seesChanges() ? Changes::waiting([$id])[$id] ?? null : null,
            'changed' => $project->contract?->lastInEstimate(),
            'came' => $request->user()->seesWorkers() && ! $project->isClosed() ? Attendance::present($id, today()) : null,
            'outside' => $request->user()->seesStock() ? Outside::count($project, $request->user()) : null,
            'transfers' => $request->user()->seesStock() && ! $project->isClosed() ? Transfer::where('project_id', $id)->where('status', 'waiting')->count() : 0,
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
        return $this->form($this->openProject($request, $id));
    }

    private function form(Project $project)
    {
        return view('projects.form', ['project' => $project, 'customers' => Customer::orderBy('name')->pluck('name', 'id'), 'version' => self::version(self::card($project))]);
    }

    /** Only what the form shows: the day of the last reminders changes every morning, and nobody has touched the card. */
    private static function card(Project $project): Project
    {
        return $project->withoutRelations()->setRawAttributes(Arr::only($project->getAttributes(), ['id', ...$project->getFillable()]));
    }

    private function validated(Request $request, Project $project): array
    {
        $data = $request->validate([
            'name' => 'required|string|max:200',
            'customer_id' => 'required|integer|exists:customers,id',
            'address' => 'nullable|string|max:250',
            'status' => ['required', Rule::in(array_keys(Project::STAGES))],
            'handed_on' => 'nullable|required_if:status,handed|'.self::DAY.'|before_or_equal:today',
            'starts_on' => 'nullable|'.self::DAY,
            'ends_on' => 'nullable|'.self::DAY.($request->filled('starts_on') ? '|after_or_equal:starts_on' : ''),
        ], [
            'status.in' => 'Siyahıdan seçin. Layihəni bağlamaq üçün onun səhifəsində “Layihəni bağla” düyməsini basın.',
            'handed_on.required_if' => 'Obyektin təhvil verildiyi günü yazın.',
        ]);
        if ($data['status'] === 'handed') {
            return $data;
        }
        // When work goes on, the box still has the old day. A new one was typed for something.
        if (isset($data['handed_on']) && $data['handed_on'] !== $project->handed_on?->format('Y-m-d')) {
            throw ValidationException::withMessages(['handed_on' => 'Obyekt təhvil verilibsə, statusu da “Təhvil verilib” seçin. Verilməyibsə, bu günü silin.']);
        }

        return [...$data, 'handed_on' => null];
    }

    public function store(Request $request)
    {
        $project = $this->projects->open($request->user(), [...$this->validated($request, new Project), ...$request->validate(['form_key' => 'nullable|uuid'])]);

        return redirect()->route('projects.show', $project->id)->with(...$project->wasRecentlyCreated ? ['success', 'Layihə yaradıldı.'] : ['warning', 'Bu layihə artıq yaradılıb, təkrar yazılmadı.']);
    }

    public function update(Request $request, int $id)
    {
        $project = $this->openProject($request, $id);
        $data = $this->validated($request, $project);
        $this->projects->save($project, $data, fn () => $this->guardVersion($request, self::card($project), $data));

        return redirect()->route('projects.show', $id)->with('success', 'Layihə saxlanıldı.');
    }

    /** "Təhvil və bağlanış": what is not finished and not paid, and the two buttons. */
    public function finish(Request $request, int $id)
    {
        $project = $this->project($request, $id);

        return view('projects.finish', ['project' => $project, 'left' => $project->isClosed() ? null : new Unfinished($project, $request->user())]);
    }

    public function handOver(Request $request, int $id)
    {
        $project = $this->openProject($request, $id);
        $data = $request->validate(['handed_on' => 'required|'.self::DAY.'|before_or_equal:today', 'file' => Attachment::RULES], ['handed_on.required' => 'Obyektin təhvil verildiyi günü yazın.', 'handed_on.before_or_equal' => 'Bu gün hələ gəlməyib.', 'file.max' => 'Fayl çox böyükdür. Ən çox 10 MB ola bilər.']);
        $isNew = $this->projects->handOver($project, $request->user(), $data['handed_on'], $data['file'] ?? null);
        $day = $project->handed_on->format('d.m.Y');

        return redirect()->route('projects.finish', $id)->with(...$isNew ? ['success', "Obyekt təhvil verildi: {$day}."] : ['warning', "Bu obyekt artıq təhvil verilib: {$day}. Gün səhvdirsə, təhvili geri alın."]);
    }

    public function takeBack(Request $request, int $id)
    {
        $isBack = $this->projects->takeBack($this->openProject($request, $id), $this->reason($request, 'geri'));

        return redirect()->route('projects.finish', $id)->with(...$isBack ? ['success', 'Təhvil geri alındı, layihə yenidən icradadır.'] : ['warning', 'Bu obyekt onsuz da təhvil verilməyib.']);
    }

    public function close(Request $request, int $id)
    {
        $this->projects->close($this->openProject($request, $id), $request->user(), (string) $request->input('version'));

        return redirect()->route('projects.show', $id)->with('success', 'Layihə bağlandı.');
    }

    public function reopen(Request $request, int $id)
    {
        $project = $this->project($request, $id);
        $machines = Machines::leftWith($project)->map(fn (Deal $deal) => $deal->machine->title())->all();
        $isOpened = $this->projects->reopen($project, $this->reason($request, 'ac'));

        // Closing has written a last day into all terms, and nobody knows for whom it is still true.
        $terms = ($project->deals()->ofPeople()->exists() ? ' Layihə bağlananda bütün razılaşmalar bitib: kim hələ işləyirsə, onun razılaşmasını açın, “Düzəliş et” düyməsini basın və son günü silin.' : '')
            .($machines ? ' Layihə bağlananda bu texnikaya “Getdi” yazılıb: '.Text::some($machines, 5).'. Hələ ərazidədirsə, “Gedən texnika” siyahısında onu açın, “Düzəliş et” düyməsini basın, getdiyi günü və saatı silin.' : '');

        return redirect()->route('projects.show', $id)->with(...$isOpened ? ['success', "Layihə yenidən açıldı.{$terms}"] : ['warning', 'Bu layihə onsuz da açıqdır.']);
    }

    public function createSite(Request $request, int $id)
    {
        return view('projects.site', ['project' => $this->mustBeInWork($this->project($request, $id, tenders: true)), 'site' => new Site]);
    }

    public function storeSite(Request $request, int $id)
    {
        $project = $this->mustBeInWork($this->project($request, $id, tenders: true));
        $request->merge(['code' => mb_strtoupper(trim((string) $request->input('code')))]);
        $site = $this->projects->addSite($project, $request->validate(['code' => ['required', 'string', 'max:12', 'regex:/^[A-Z0-9.-]+$/'], 'name' => 'required|string|max:150']));

        return redirect()->to($project->url())->with('success', "{$site->code} əlavə edildi.");
    }

    /** The general area is called the same in every project. */
    private static function building(Project $project, int $id): Site
    {
        return $project->sites()->where('code', '!=', Site::GENERAL)->findOrFail($id);
    }

    public function editSite(Request $request, int $id, int $line)
    {
        $project = $this->mustBeInWork($this->project($request, $id, tenders: true));
        $site = self::building($project, $line);

        return view('projects.site', ['project' => $project, 'site' => $site, 'version' => self::version($site)]);
    }

    public function updateSite(Request $request, int $id, int $line)
    {
        $project = $this->mustBeInWork($this->project($request, $id, tenders: true));
        $site = self::building($project, $line);
        $this->projects->renameSite($project, $site, $request->validate(['name' => 'required|string|max:150'])['name'], fn () => $this->guardVersion($request, $site));

        return redirect()->to($project->url())->with('success', "{$site->code}: ad saxlanıldı.");
    }

    public function journal()
    {
        return view('journal', ['entries' => LogEntry::with(['user', 'project'])->orderByDesc('id')->simplePaginate(self::PAGE, pageName: 'sehife')]);
    }
}
