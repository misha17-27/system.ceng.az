<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\FindsChanges;
use App\Support\Change\Changes;
use Illuminate\Http\Request;

/** From the manager to the director, to the customer and back, and the decision. The customer answers in CabinetChangeController. */
class ChangeAnswerController extends Controller
{
    use FindsChanges;

    public function __construct(private Changes $changes) {}

    public function forward(Request $request, int $id)
    {
        return $this->back($this->openChange($request, $id));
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
        return $this->back($this->openChange($request, $id));
    }

    public function refuse(Request $request, int $id)
    {
        return $this->back($this->openChange($request, $id));
    }
}
