<?php

namespace App\Http\Controllers;

use App\Models\Deal;
use App\Models\Performer;
use App\Support\Labour\Performers;
use App\Support\Money\Wages;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** The common list of masters, crews and contractors. Nobody opens a card here: it comes with the terms, or with the first mark at the gate. */
class PerformerController extends Controller
{
    public function __construct(private Performers $performers) {}

    public function index(Request $request)
    {
        $query = $this->word($request, 'q');

        return view('performers.index', ['performers' => Performer::matching($query)->with('crew')->simplePaginate(self::PAGE, pageName: 'sehife')->withQueryString(), 'query' => $query]);
    }

    /** Only the projects of whoever looks. That there are others is said without their names. */
    public function show(Request $request, int $id)
    {
        $performer = Performer::with(['crew', 'people'])->findOrFail($id);
        $deals = Deal::visibleTo($request->user())->with([...Deal::NAMED, 'project'])->where('performer_id', $id)->orderByDesc('starts_on')->orderByDesc('id')->get();
        $projects = $deals->pluck('project')->unique('id')->sortByDesc('id')->values();
        $all = Deal::where('performer_id', $id)->distinct()->pluck('project_id');

        return view('performers.show', [
            'performer' => $performer, 'projects' => $projects, 'deals' => $deals->groupBy('project_id'), 'isElsewhere' => $all->diff($projects->pluck('id'))->isNotEmpty(),
            'wages' => $request->user()->seesWages() ? new Wages($projects->pluck('id')->all()) : null, 'canDrop' => $all->isEmpty(),
        ]);
    }

    public function edit(int $id)
    {
        $performer = Performer::findOrFail($id);

        return view('performers.form', ['performer' => $performer, 'crews' => Performer::where('kind', 'crew')->whereKeyNot($id)->orderBy('name')->pluck('name', 'id'), 'version' => self::version($performer)]);
    }

    public function update(Request $request, int $id)
    {
        $performer = Performer::findOrFail($id);
        $data = $request->validate([
            'kind' => ['required', Rule::in(array_keys(Performer::KINDS))], 'name' => 'required|string|max:150', 'phone' => 'nullable|string|max:40', 'speciality' => 'nullable|string|max:150',
            'crew_id' => ['nullable', 'integer', 'digits_between:1,15', Rule::exists('performers', 'id')->where('kind', 'crew')->whereNot('id', $id)], 'note' => 'nullable|string|max:300',
        ], ['name.required' => 'Adını yazın.', 'crew_id.*' => 'Briqadanı siyahıdan seçin.', 'kind.*' => 'Siyahıdan seçin.']);
        $this->performers->update($performer, [...array_fill_keys(['phone', 'speciality', 'note'], null), ...$data, 'crew_id' => isset($data['crew_id']) ? (int) $data['crew_id'] : null], fn (array $card) => $this->guardVersion($request, $performer, $card));

        return redirect()->route('performers.show', $id)->with('success', 'Kart saxlanıldı.');
    }

    public function destroy(int $id)
    {
        // A second press finds nothing, and that is just what was asked for.
        if ($performer = Performer::find($id)) {
            $this->performers->drop($performer);
        }

        return redirect()->route('performers')->with('success', 'Kart silindi.');
    }
}
