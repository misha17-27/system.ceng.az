<?php

namespace App\Http\Controllers;

use App\Models\Approval;
use App\Models\Attachment;
use App\Models\Change;
use App\Models\DailyReport;
use App\Models\MoneyOperation;
use App\Models\Project;
use App\Models\ReportWork;
use App\Models\Site;
use App\Models\User;
use App\Support\Change\CustomerView;
use App\Support\Control\Cabinet;
use App\Support\Money\Settled;
use App\Support\Report\Progress;
use App\Support\Schedule\PlannedWork;
use App\Support\Schedule\Schedule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/** The customer's page. The director and the manager open the very same page and see exactly what the customer does. */
class CabinetController extends Controller
{
    /** Photos on one page. */
    private const PHOTOS = 24;

    /** Changes of the contract on one page. The photos and the documents stand under them. */
    private const CHANGES = 5;

    public function __construct(private Cabinet $cabinet) {}

    public function index(Request $request)
    {
        $projects = $request->user()->visibleProjects()->orderByRaw("case when status = 'closed' then 1 else 0 end")->orderByDesc('id')->get();

        if ($projects->count() === 1) {
            return $this->page($request->user(), $projects->first());
        }
        $open = $projects->where('status', '!=', 'closed')->modelKeys();

        return view('cabinet.index', [
            'projects' => $projects, 'asked' => Approval::whereIntegerInRaw('project_id', $open)->where('status', 'sent')->pluck('project_id')->countBy(),
            'changes' => $request->user()->seesAgreedPrices() ? Change::whereIntegerInRaw('project_id', $open)->where('status', 'asked')->pluck('project_id')->countBy() : collect(),
        ]);
    }

    public function show(Request $request, int $id)
    {
        return $this->page($request->user(), $this->project($request, $id));
    }

    private function page(User $user, Project $project)
    {
        // The daily reports have a mark of the same name.
        $files = fn (string $type) => Attachment::forCabinet($project, $type)->where('attachments.visible_to_customer', true);
        // Prices of the sale stand on every sheet.
        $changes = CustomerView::sent($project)->when(! $user->seesAgreedPrices(), fn (Builder $changes) => $changes->whereRaw('1 = 0'))->simplePaginate(self::CHANGES, pageName: 'deyisiklik')->withQueryString()->fragment('deyisiklikler');
        $changes->each(fn (Change $change) => $change->setRelation('project', $project));

        return view('cabinet.show', [
            'project' => $project, 'changes' => $changes, 'changesFirst' => $changes->isNotEmpty() && (! $changes->onFirstPage() || $changes->first()->status === 'asked'), 'agrees' => $changes->isNotEmpty() && $user->mayAgree($project),
            'asked' => $project->isClosed() ? collect() : CabinetApprovalController::questions($project)->where('status', 'sent')->get(), 'answers' => $user->mayApprove($project),
            'hasApprovals' => Approval::where('project_id', $project->id)->whereNotNull('sent_at')->exists(),
            'percent' => (new Progress($project))->percent(), 'changed' => $project->contract?->lastInEstimate(isAgreed: true), 'contact' => $project->contact(),
            'documents' => $files('project')->orderBy('original_name')->orderBy('id')->get(),
            'photos' => $this->photos($files('report')),
        ]);
    }

    /** One of the parts that are opened as a whole. Whoever opens them can look at it before the customer does: nobody else, for a customer may do some work here, too. */
    public function section(Request $request, int $id, string $section)
    {
        $project = $this->project($request, $id)->load(['sites', 'estimates']);
        abort_unless($project->opens($section) || $request->user()->editsCabinet(), 404);

        return view("cabinet.{$section}", ['project' => $project, 'title' => Cabinet::SECTIONS[$section], ...match ($section) {
            // Only the plan in force. Who answers for a work, what it waits for and how far it is behind is nobody's business outside.
            'qrafik' => ['works' => $this->paged($this->planned($project))],
            'hesabatlar' => ['reports' => $reports = DailyReport::forCustomer($project)->with(['site', 'works.line', 'attachments' => fn ($query) => $query->where('visible_to_customer', true)])->orderByDesc('work_date')->orderByDesc('id')->simplePaginate(20, pageName: 'sehife'), 'volumes' => Progress::within($id, ReportWork::newModelInstance()->newCollection($reports->getCollection()->flatMap->works->all()))],
            'odenisler' => ['settled' => (new Settled([$id]))->of($id), 'contract' => $project->contract, 'money' => MoneyOperation::whereIn('kind', Settled::KINDS)->where('project_id', $id)->whereNull('reverses_id')->whereDoesntHave('reversal')->orderBy('happened_on')->orderBy('id')->get()],
        }]);
    }

    /** @return Collection<int, PlannedWork> building after building, each as the plan has it */
    private function planned(Project $project): Collection
    {
        $works = (new Schedule($project))->works->reject(fn (PlannedWork $work) => $work->isGone())->groupBy(fn (PlannedWork $work) => $work->task->line->site_id);

        return $project->sites->toBase()->flatMap(fn (Site $site) => $works[$site->id] ?? []);
    }

    /** The newest day first. */
    private function photos($query)
    {
        return $query->join('daily_reports', 'daily_reports.id', '=', 'attachments.attachable_id')->orderByDesc('work_date')->orderBy('attachments.id')
            ->select('attachments.*')->with('attachable.site')->simplePaginate(self::PHOTOS, pageName: 'sehife')->withQueryString()->fragment('fotolar');
    }

    /** "Sifarişçi nəyi görsün?": the three parts, the photos, the documents and the reports. */
    public function files(Request $request, int $id)
    {
        $project = $this->project($request, $id);

        return view('cabinet.files', [
            'project' => $project, 'edits' => $request->user()->opensCabinet($project) && ! $project->isClosed(), 'version' => self::version(self::parts($project)),
            'documents' => $project->attachments()->with('user')->get(),
            'photos' => $this->photos(Attachment::forCabinet($project, 'report')),
            'reports' => DailyReport::where('project_id', $id)->where('status', 'approved')->current()->with('site')->orderByDesc('work_date')->orderByDesc('id')->simplePaginate(self::PAGE, pageName: 'hesabat')->withQueryString()->fragment('hesabatlar'),
        ]);
    }

    /** The mark of the three ticks: whatever else is saved about the project does not concern them. */
    private static function parts(Project $project): Project
    {
        return $project->withoutRelations()->setRawAttributes(Arr::only($project->getAttributes(), ['id', 'cabinet']));
    }

    /** Whoever sees the page need not be the one who decides, and in a closed project nobody does any more. */
    private function opening(Request $request, int $id): Project
    {
        $project = $this->openProject($request, $id);
        abort_unless($request->user()->opensCabinet($project), 403);

        return $project;
    }

    public function sections(Request $request, int $id)
    {
        $project = $this->opening($request, $id);
        $open = $request->validate(['sections' => 'array', 'sections.*' => ['required', Rule::in(array_keys(Cabinet::SECTIONS))]])['sections'] ?? [];
        $isNew = $this->cabinet->sections($project, $open, fn () => $this->guardVersion($request, self::parts($project)));

        return redirect()->route('cabinet.files', $id)->with(...$isNew ? ['success', 'Yadda saxlanıldı. Sifarişçi indi bunları görür: '.(implode(', ', array_intersect_key(Cabinet::SECTIONS, array_flip($project->cabinet ?? []))) ?: 'bölmələrin heç birini').'.'] : ['success', 'Heç nə dəyişmədi.']);
    }

    public function choose(Request $request, int $id)
    {
        $project = $this->opening($request, $id);

        return $this->toPart(url()->previous(route('cabinet.files', $id)), 'fotolar')->with(...self::told('foto', 'fotonu', $this->cabinet->choose($project, ...self::ticks($request, self::PHOTOS))));
    }

    public function shown(Request $request, int $id)
    {
        $project = $this->opening($request, $id);

        return $this->toPart(url()->previous(route('cabinet.files', $id)), 'hesabatlar')->with(...self::told('hesabat', 'hesabatı', $this->cabinet->reports($project, ...self::ticks($request, self::PAGE))));
    }

    /** @return array{array<int, bool>, array<int>} what stood on the page and whether the customer saw it, and what is ticked now */
    private static function ticks(Request $request, int $most): array
    {
        $data = $request->validate(['shown' => "required|array|max:{$most}", 'shown.*' => 'required|boolean', 'ticked' => 'array', 'ticked.*' => 'integer']);

        return [array_map(fn (mixed $open) => (bool) $open, array_filter($data['shown'], is_int(...), ARRAY_FILTER_USE_KEY)), array_map(fn (mixed $row) => (int) $row, $data['ticked'] ?? [])];
    }

    /** @param array{int, int, int} $done see Cabinet::choose() @return array{string, string} */
    private static function told(string $what, string $whom, array $done): array
    {
        [$new, $old, $others] = $done;
        $said = match (true) {
            $new && $old => "Sifarişçi üçün {$new} {$what} açıldı, {$old} {$what} bağlandı.",
            $new > 0 => "Sifarişçi üçün {$new} {$what} açıldı.",
            $old > 0 => "Sifarişçi üçün {$old} {$what} bağlandı.",
            default => 'Heç nə dəyişmədi.',
        };

        return $others ? ['warning', "{$said} Bu arada başqa əməkdaş {$others} {$whom} açıb və ya bağlayıb, onun seçimi saxlanıldı. Siyahını yoxlayın."] : ['success', $said];
    }

    public function upload(Request $request, int $id)
    {
        $project = $this->opening($request, $id);
        $file = $request->validate(['file' => ['required', ...array_slice(Attachment::RULES, 1)]], ['file.required' => 'Fayl seçin.', 'file.max' => 'Fayl çox böyükdür. Ən çox 10 MB ola bilər.'])['file'];

        return redirect()->route('cabinet.files', $id)->with(...($this->cabinet->add($project, $request->user(), $file)
            ? ['success', 'Sənəd əlavə edildi. Sifarişçi onu hələ görmür: göstərmək üçün “Sifarişçiyə aç” düyməsini basın.'] : ['warning', 'Bu sənəd artıq əlavə edilib.']));
    }

    private function document(Project $project, int $line): Attachment
    {
        return $project->attachments()->findOrFail($line);
    }

    public function open(Request $request, int $id, int $line)
    {
        $project = $this->opening($request, $id);
        $file = $this->document($project, $line);
        $open = $request->boolean('open');
        $this->cabinet->show($project, $file, $open);

        return redirect()->route('cabinet.files', $id)->with('success', $file->original_name.($open ? ': sifarişçi indi bu sənədi görür.' : ': sifarişçi artıq bu sənədi görmür.'));
    }

    public function drop(Request $request, int $id, int $line)
    {
        $project = $this->opening($request, $id);
        // Pressing the button twice is no mistake.
        if ($file = $project->attachments()->find($line)) {
            $this->cabinet->drop($project, $file);
        }

        return redirect()->route('cabinet.files', $id)->with('success', 'Sənəd silindi.');
    }
}
