<?php

namespace App\Http\Controllers;

use App\Models\Change;
use App\Models\ChangeAnswer;
use App\Models\Project;
use App\Models\User;
use App\Support\Change\Changes;
use App\Support\Change\CustomerView;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Changes of the contract as the customer sees them: the sheet that was sent, and the answer to it. The director and the manager open the very same page and have no buttons there. */
class CabinetChangeController extends Controller
{
    public function __construct(private Changes $changes) {}

    /** Only what was sent: whatever is counted or written down from a paper before that is not for the customer. Prices of the sale stand on it. */
    private function sheet(User $user, Project $project, int $line): ChangeAnswer
    {
        abort_unless($user->seesAgreedPrices(), 404);
        $change = Change::where('project_id', $project->id)->whereHas('answers', fn (Builder $sheets) => $sheets->whereKey($line)->whereNotNull('sent_at'))->with(['answers.user', 'answers.sender', 'answers.attachments'])->firstOrFail()->setRelation('project', $project);

        return $change->answers->find($line);
    }

    public function show(Request $request, int $id, int $line)
    {
        [$user, $project] = [$request->user(), $this->project($request, $id)->load('contract')];
        $sheet = $this->sheet($user, $project, $line);
        [$change, $isLast] = [$sheet->change, $sheet->change->lastSheet()->is($sheet)];
        $view = new CustomerView($change);
        if ($isLast) {
            $this->changes->seen($sheet, $user);
        }
        $isWaiting = $isLast && $view->state === 'asked' && ! $project->isClosed();

        return view('cabinet.change', [
            'project' => $project, 'contract' => $project->contract, 'change' => $change, 'sheet' => $sheet, 'view' => $view, 'isLast' => $isLast, 'isCurrent' => $isCurrent = $view->isCurrent($sheet), 'now' => $isCurrent ? CustomerView::contract($sheet) : null,
            'rows' => $this->paged(collect($sheet->lines))->fragment('isler'), 'answers' => $isWaiting && $user->mayAgree($project), 'people' => $isWaiting ? $project->representatives('may_agree') : null,
            'files' => $change->attachments()->where('visible_to_customer', true)->get(),
            // What was signed by hand and never went through the cabinet belongs to the last sheet.
            'papers' => $isLast ? $change->answers->whereNull('sent_at')->whereNotNull('answer')->values() : collect(), 'others' => $change->answers->whereNotNull('sent_at')->reject(fn (ChangeAnswer $other) => $other->is($sheet))->reverse()->values(),
        ]);
    }

    public function answer(Request $request, int $id, int $line)
    {
        $project = $this->openProject($request, $id);
        $sheet = $this->sheet($request->user(), $project, $line);
        $data = $request->validate(['answer' => ['required', Rule::in(array_keys(ChangeAnswer::ANSWERS))], 'comment' => 'nullable|string|max:1000'], ['answer.*' => 'Cavabınızı seçin: “Razıyam” və ya “Razı deyiləm”.']);
        $done = $this->changes->answer($sheet, $request->user(), $data['answer'], $data['comment'] ?? null);
        $more = Change::where('project_id', $id)->where('status', 'asked')->count();
        $said = match (true) {
            ! $done => 'Cavabınız artıq qeyd olunub.',
            $data['answer'] === 'yes' => 'Razılığınız qeyd olundu.',
            default => 'Cavabınız qeyd olundu: razı deyilsiniz.',
        };

        return redirect()->route('cabinet.change', [$id, $line])->with($done ? 'success' : 'warning', $said.($more ? " Daha {$more} dəyişiklik cavabınızı gözləyir." : ''));
    }
}
