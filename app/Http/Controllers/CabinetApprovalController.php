<?php

namespace App\Http\Controllers;

use App\Models\Approval;
use App\Models\ApprovalItem;
use App\Models\Project;
use App\Support\Approval\Approvals;
use App\Support\Approval\Clearance;
use App\Support\Text;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** The materials that the customer is asked about, on the customer's side. The staff opens the very same pages and has no buttons there. */
class CabinetApprovalController extends Controller
{
    public function __construct(private Approvals $approvals) {}

    /** What waits for an answer first, and then all that has been said. */
    public function index(Request $request, int $id)
    {
        $project = $this->project($request, $id);

        return view('cabinet.approvals', [
            'project' => $project, 'answers' => ! $project->isClosed() && $request->user()->mayApprove($project), 'approvals' => self::questions($project)->simplePaginate(self::PAGE, pageName: 'sehife'),
        ]);
    }

    /** What the customer has been asked, each in its newest version. */
    public static function questions(Project $project): Builder
    {
        return Approval::where('project_id', $project->id)->newest(sent: true)->with(['options', 'items.site', ...self::items()])->inOrder();
    }

    /** @return list<string> */
    private static function items(): array
    {
        return array_map(fn (string $name) => "items.{$name}", ApprovalItem::ITEM);
    }

    private function find(Project $project, int $line): Approval
    {
        return Approval::where('project_id', $project->id)->whereNotNull('sent_at')->with(['sender', 'decider', 'attachments', 'options.attachments', 'items.site', ...self::items()])->findOrFail($line)->setRelation('project', $project);
    }

    public function show(Request $request, int $id, int $line)
    {
        [$user, $project] = [$request->user(), $this->project($request, $id)];
        $approval = $this->find($project, $line);
        if ($user->isOutsider()) {
            $this->approvals->seen($approval, $user);
        }

        return view('cabinet.approval', [
            'approval' => $approval, 'project' => $project, 'answers' => $approval->isWaiting() && ! $project->isClosed() && $user->mayApprove($project),
            'already' => $approval->isWaiting() ? Clearance::already($approval) : null, 'isReplaced' => Clearance::isReplaced($approval),
            'versions' => Approval::where('project_id', $id)->where('number', $approval->number)->whereNotNull('sent_at')->whereKeyNot($line)->with(['options', 'decider'])->orderByDesc('version')->get(),
        ]);
    }

    public function answer(Request $request, int $id, int $line)
    {
        [$user, $project] = [$request->user(), $this->openProject($request, $id)];
        $approval = $this->find($project, $line);
        abort_unless($user->mayApprove($project), 403);
        $data = $request->validate(['answer' => ['required', Rule::in(array_keys(Approval::ANSWERS))], 'option' => 'nullable|integer', 'comment' => 'nullable|string|max:1000'], ['answer.*' => 'Qərarınızı seçin.']);
        $comment = $data['comment'] ?? null;
        if ($data['answer'] !== 'approved' && $comment === null) {
            throw ValidationException::withMessages(['comment' => $data['answer'] === 'refused' ? 'Niyə rədd edirsiniz? Qısa yazın.' : 'Nəyi dəyişmək lazımdır? Qısa yazın.']);
        }
        $option = $approval->options->count() === 1 ? $approval->options->first()->id : (int) ($data['option'] ?? 0);
        $done = $this->approvals->answer($approval, $user, $data['answer'], $option, $comment);
        $more = Approval::where('project_id', $id)->where('status', 'sent')->count();
        $said = $done ? 'Qərarınız qeyd olundu: '.Text::lower(Approval::STATUSES[$data['answer']]).'.' : 'Qərarınız artıq qeyd olunub.';

        return redirect()->route('cabinet.approvals', $id)->with($done ? 'success' : 'warning', $said.($more ? " Daha {$more} material qərarınızı gözləyir." : ''));
    }
}
