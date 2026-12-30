<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\FindsChanges;
use Illuminate\Http\Request;

/** By how many days a request moves the end of the contract, and what it does to the works of the schedule. */
class ChangeDaysController extends Controller
{
    use FindsChanges;

    public function edit(Request $request, int $id)
    {
        return app(ChangeController::class)->show($request, $id);
    }

    public function update(Request $request, int $id)
    {
        return $this->back($this->openChange($request, $id));
    }
}
