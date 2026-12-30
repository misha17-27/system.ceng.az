<?php

namespace App\Http\Controllers;

use App\Models\Approval;
use App\Models\Attachment;
use App\Models\Project;
use App\Models\User;
use App\Support\Control\Cabinet;
use App\Support\Report\Progress;
use Illuminate\Http\Request;

/** The customer's page. The director and the manager open the very same page and see exactly what the customer does. */
class CabinetController extends Controller
{
    /** Photos on one page. */
    private const PHOTOS = 24;

    public function __construct(private Cabinet $cabinet) {}

    public function index(Request $request)
    {
        $projects = $request->user()->visibleProjects()->orderByRaw("case when status = 'closed' then 1 else 0 end")->orderByDesc('id')->get();

        return $projects->count() === 1 ? $this->page($request->user(), $projects->first()) : view('cabinet.index', [
            'projects' => $projects, 'asked' => Approval::whereIntegerInRaw('project_id', $projects->where('status', '!=', 'closed')->modelKeys())->where('status', 'sent')->pluck('project_id')->countBy(),
        ]);
    }

    public function show(Request $request, int $id)
    {
        return $this->page($request->user(), $this->project($request, $id));
    }

    private function page(User $user, Project $project)
    {
        $files = fn (string $type) => Attachment::forCabinet($project, $type)->where('visible_to_customer', true);

        return view('cabinet.show', [
            'project' => $project,
            'asked' => $project->isClosed() ? collect() : CabinetApprovalController::questions($project)->where('status', 'sent')->get(), 'answers' => $user->mayApprove($project),
            'hasApprovals' => Approval::where('project_id', $project->id)->whereNotNull('sent_at')->exists(),
            'percent' => (new Progress($project))->percent(), 'changed' => $project->contract?->lastInEstimate(),
            'documents' => $files('project')->orderBy('original_name')->orderBy('id')->get(),
            'photos' => $this->photos($files('report')),
        ]);
    }

    /** The newest day first. */
    private function photos($query)
    {
        return $query->join('daily_reports', 'daily_reports.id', '=', 'attachments.attachable_id')->orderByDesc('work_date')->orderBy('attachments.id')
            ->select('attachments.*')->with('attachable.site')->simplePaginate(self::PHOTOS, pageName: 'sehife')->withQueryString()->fragment('fotolar');
    }

    public function files(Request $request, int $id)
    {
        $project = $this->project($request, $id);

        return view('cabinet.files', [
            'project' => $project, 'edits' => $request->user()->editsCabinet() && ! $project->isClosed(),
            'documents' => $project->attachments()->with('user')->get(),
            'photos' => $this->photos(Attachment::forCabinet($project, 'report')->with('attachable.corrections')),
        ]);
    }

    public function choose(Request $request, int $id)
    {
        $project = $this->openProject($request, $id);
        $data = $request->validate(['shown' => 'required|array|max:'.self::PHOTOS, 'shown.*' => 'required|boolean', 'ticked' => 'array', 'ticked.*' => 'integer']);
        $shown = array_map(fn (mixed $open) => (bool) $open, array_filter($data['shown'], is_int(...), ARRAY_FILTER_USE_KEY));
        [$new, $old, $others] = $this->cabinet->choose($project, $shown, array_map(fn (mixed $photo) => (int) $photo, $data['ticked'] ?? []));
        $done = match (true) {
            $new && $old => "Sifarişçi üçün {$new} foto açıldı, {$old} foto bağlandı.",
            $new > 0 => "Sifarişçi üçün {$new} foto açıldı.",
            $old > 0 => "Sifarişçi üçün {$old} foto bağlandı.",
            default => 'Heç nə dəyişmədi.',
        };

        return $this->toPart(url()->previous(route('cabinet.files', $id)), 'fotolar')
            ->with(...($others ? ['warning', "{$done} Bu arada başqa əməkdaş {$others} fotonu açıb və ya bağlayıb, onun seçimi saxlanıldı. Siyahını yoxlayın."] : ['success', $done]));
    }

    public function upload(Request $request, int $id)
    {
        $project = $this->openProject($request, $id);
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
        $project = $this->openProject($request, $id);
        $file = $this->document($project, $line);
        $open = $request->boolean('open');
        $this->cabinet->show($project, $file, $open);

        return redirect()->route('cabinet.files', $id)->with('success', $file->original_name.($open ? ': sifarişçi indi bu sənədi görür.' : ': sifarişçi artıq bu sənədi görmür.'));
    }

    public function drop(Request $request, int $id, int $line)
    {
        $project = $this->openProject($request, $id);
        // Pressing the button twice is no mistake.
        if ($file = $project->attachments()->find($line)) {
            $this->cabinet->drop($project, $file);
        }

        return redirect()->route('cabinet.files', $id)->with('success', 'Sənəd silindi.');
    }
}
