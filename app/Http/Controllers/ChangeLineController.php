<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\FindsChanges;
use App\Support\Change\Changes;
use Illuminate\Http\Request;

/** What a request changes in the estimates: its rows, the sum, and what becomes of the material that is too much then. */
class ChangeLineController extends Controller
{
    use FindsChanges;

    public function __construct(private Changes $changes) {}

    public function create(Request $request, int $id)
    {
        return app(ChangeController::class)->show($request, $id);
    }

    public function store(Request $request, int $id)
    {
        return $this->back($this->openChange($request, $id));
    }

    public function destroy(Request $request, int $id, int $line)
    {
        return $this->back($this->openChange($request, $id));
    }

    public function amount(Request $request, int $id)
    {
        return $this->back($this->openChange($request, $id));
    }

    public function surplus(Request $request, int $id)
    {
        return $this->back($this->openChange($request, $id));
    }

    public function ready(Request $request, int $id)
    {
        $change = $this->openChange($request, $id);

        return $this->back($change)->with(...$this->changes->ready($change, $request->user()) ? ['success', 'Hesab hazırdır. İndi növbə layihə rəhbərindədir.'] : ['warning', 'Bu artıq qeyd olunub.']);
    }
}
