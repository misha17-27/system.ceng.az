<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\FindsChanges;
use App\Support\Change\Changes;
use App\Support\Drawing\DrawingCheck;
use Illuminate\Http\Request;

/** From the manager to the director, to the customer and back, and the decision. The customer answers in CabinetChangeController. */
class ChangeAnswerController extends Controller
{
    use FindsChanges;

    public function __construct(private Changes $changes) {}

    public function forward(Request $request, int $id)
    {
        $change = $this->openChange($request, $id);
        $note = $request->validate(['note' => 'nullable|string|max:1000'])['note'] ?? null;

        return $this->back($change)->with(...$this->changes->forward($change, $request->user(), $note) ? ['success', 'Sorğu şirkət rəhbərinə göndərildi.'] : ['warning', 'Bu sorğu artıq şirkət rəhbərindədir.']);
    }

    public function giveBack(Request $request, int $id)
    {
        $change = $this->openChange($request, $id);
        $done = $this->changes->giveBack($change, $request->user(), $this->reason($request, 'geri'));

        return $this->back($change)->with(...$done ? ['success', 'Sorğu yenidən hesablanır.'] : ['warning', 'Bu sorğu artıq yenidən hesablanır.']);
    }

    /** What the customer has said on paper, in a letter or in a messenger. */
    public function paper(Request $request, int $id)
    {
        return $this->back($this->change($request, $id));
    }

    public function create(Request $request, int $id)
    {
        return app(ChangeController::class)->show($request, $id);
    }

    public function send(Request $request, int $id)
    {
        return $this->back($this->openChange($request, $id));
    }

    public function approve(Request $request, int $id)
    {
        $change = $this->openChange($request, $id);
        if (! $this->changes->approve($change, $request->user(), $this->unchanged($request))) {
            return $this->back($change)->with('warning', 'Bu dəyişiklik artıq təsdiqlənib.');
        }
        $contract = $change->project->contract;
        // Somebody has planned another day for the project, and that is not for the contract to change.
        $day = $change->project->ends_on?->isSameDay($contract->endsOn()) === false && $change->days !== 0 ? " Layihənin öz son günü dəyişmədi: {$change->project->ends_on->format('d.m.Y')}." : '';

        return $this->back($change)->with('success', 'Dəyişiklik təsdiqləndi. Müqavilə indi '.azn($contract->sum())." AZN, son gün {$contract->endsOn()->format('d.m.Y')}.{$day}".DrawingCheck::again($change->project));
    }

    public function refuse(Request $request, int $id)
    {
        $change = $this->openChange($request, $id);
        $done = $this->changes->refuse($change, $request->user(), $this->reason($request, 'redd'));

        return $this->back($change)->with(...$done ? ['success', 'Dəyişiklik rədd edildi.'] : ['warning', 'Bu dəyişiklik artıq rədd edilib.']);
    }
}
