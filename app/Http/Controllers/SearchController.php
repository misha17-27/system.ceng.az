<?php

namespace App\Http\Controllers;

use App\Support\Search;
use App\Support\Voice;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class SearchController extends Controller
{
    public function index(Request $request)
    {
        $query = $this->word($request, 'q');
        $search = new Search($request->user(), $query);
        $pages = $search->pages();
        if ($pages->count() === 1) {
            return redirect()->to($pages[0]['url']);
        }

        return view('search', ['query' => $query, 'choose' => $pages->isNotEmpty(), 'groups' => $pages->isNotEmpty() ? [$search->heading() => $pages] : $search->everything()]);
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
