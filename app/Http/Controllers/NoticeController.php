<?php

namespace App\Http\Controllers;

use App\Models\Notice;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class NoticeController extends Controller
{
    public function index(Request $request)
    {
        return view('notices.index', ['notices' => Notice::for($request->user())->with('project')->orderByRaw('case when read_at is null then 0 else 1 end')->orderByDesc('created_at')->orderBy('id')->simplePaginate(self::PAGE, pageName: 'sehife')]);
    }

    /** Leads to the page it is about. */
    public function open(Request $request, string $notice)
    {
        $found = Notice::for($request->user())->findOrFail($notice);
        if ($found->read_at === null) {
            $found->forceFill(['read_at' => now()])->save();
        }

        return redirect($found->url());
    }

    public function readAll(Request $request)
    {
        // The reminders of a project may be counted at the same moment, and the database breaks one of the two off. To mark them once more does no harm.
        DB::transaction(fn () => Notice::for($request->user())->whereNull('read_at')->update(['read_at' => now()]), attempts: 3);

        return redirect()->route('notices');
    }
}
