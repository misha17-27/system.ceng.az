<?php

namespace App\Http\Controllers;

use App\Models\ChangeAnswer;
use Illuminate\Http\Request;

/** Changes of the contract as the customer sees them: the sheet that was sent, and the answer to it. */
class CabinetChangeController extends Controller
{
    /** Only what was sent: whatever is counted or written down from a paper before that is not for the customer. */
    private function sheet(Request $request, int $id, int $line): ChangeAnswer
    {
        return ChangeAnswer::with('change.project')->whereRelation('change', 'project_id', $this->project($request, $id)->id)->whereNotNull('sent_at')->findOrFail($line);
    }

    public function show(Request $request, int $id, int $line)
    {
        $this->sheet($request, $id, $line);

        return app(CabinetController::class)->show($request, $id);
    }

    public function answer(Request $request, int $id, int $line)
    {
        $this->sheet($request, $id, $line);

        return redirect()->route('cabinet.change', [$id, $line]);
    }
}
