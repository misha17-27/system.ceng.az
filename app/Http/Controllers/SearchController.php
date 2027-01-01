<?php

namespace App\Http\Controllers;

use App\Support\Search\Search;
use App\Support\Voice;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class SearchController extends Controller
{
    public function index(Request $request)
    {
        $query = $this->word($request, 'q', Search::LENGTH);
        $search = new Search($request->user(), $query);
        if ($search->page !== null) {
            // What was said stays in the field of the page that opens: if it was heard wrong, it can be corrected there.
            return redirect()->to($search->page)->with('asked', $query);
        }
        $only = $this->word($request, 'bolme');

        return view('search', ['query' => $query, 'search' => $search, 'only' => isset($search->groups[$only]) ? $only : null]);
    }

    /** The page puts the text into the field, where it can be corrected. */
    public function voice(Request $request)
    {
        $request->validate(['sound' => 'required|file'], ['sound.*' => 'Səs yazısı gəlmədi.']);
        if (! Voice::ready() || ! Voice::isRecording($request->file('sound'))) {
            throw ValidationException::withMessages(['sound' => Voice::ready() ? 'Bu səs yazısı oxunmur.' : 'Səslə axtarış hələ qurulmayıb.']);
        }

        return ['text' => Voice::text($request->file('sound')) ?? throw ValidationException::withMessages(['sound' => 'Səs başa düşülmədi.'])];
    }
}
