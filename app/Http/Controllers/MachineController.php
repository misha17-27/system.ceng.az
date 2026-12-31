<?php

namespace App\Http\Controllers;

use App\Models\Deal;
use App\Models\Machine;
use App\Support\Labour\Machines;
use App\Support\Report\MachineTime;
use Brick\Math\BigDecimal;
use Illuminate\Http\Request;

/** The common list of machines. Nobody opens a card here: it comes along with the machine, see Machines::arrive(). */
class MachineController extends Controller
{
    public function __construct(private Machines $machines) {}

    /** Where each of them stands now. A project of others is there without its name. */
    public function index(Request $request)
    {
        $query = $this->word($request, 'q');
        $machines = Machine::matching($query)->simplePaginate(self::PAGE, pageName: 'sehife')->withQueryString();

        return view('machines.index', ['machines' => $machines, 'query' => $query, 'whose' => Machines::whose($machines), 'places' => Machine::places($machines->modelKeys(), $request->user())]);
    }

    /** Where it stood and how long it worked, only in the projects of whoever looks. */
    public function show(Request $request, int $id)
    {
        $machine = Machine::findOrFail($id);
        $mine = fn () => Deal::visibleTo($request->user())->stood()->where('machine_id', $id);
        $stays = $mine()->with([...Deal::NAMED, 'project', 'site'])->orderByDesc('starts_on')->orderByDesc('id')->simplePaginate(self::PAGE, pageName: 'sehife')->withQueryString();
        $units = $mine()->pluck('unit', 'id');
        $times = MachineTime::totals($units->keys()->all());
        $others = Deal::stood()->where('machine_id', $id)->whereNotIn('project_id', $request->user()->visibleProjects()->select('projects.id'));

        return view('machines.show', [
            'machine' => $machine, 'stays' => $stays, 'times' => $times, 'owner' => Machine::lastStays([$id])->get($id)?->performer, 'isElsewhere' => (clone $others)->exists(), 'isElsewhereNow' => $others->whereNull('ends_on')->exists(),
            'worked' => $units->map(fn (string $unit, int $deal) => (object) ['unit' => $unit, 'done' => $times[$deal]->done])->groupBy('unit')->map(fn ($rows) => $rows->reduce(fn (BigDecimal $sum, object $row) => $sum->plus($row->done), BigDecimal::zero()))->filter->isPositive(),
            'canDrop' => ! $machine->deals()->exists(),
        ]);
    }

    public function edit(int $id)
    {
        $machine = Machine::findOrFail($id);

        return view('machines.form', ['machine' => $machine, 'version' => self::version($machine)]);
    }

    public function update(Request $request, int $id)
    {
        $machine = Machine::findOrFail($id);
        $data = $request->validate([
            'kind' => 'required|string|max:150', 'number' => 'nullable|string|max:60', 'is_own' => 'required|in:0,1', 'owner' => 'nullable|string|max:150', 'note' => 'nullable|string|max:300',
        ], ['kind.required' => 'Nə texnikadır? Yazın. Məsələn: Ekskavator', 'is_own.*' => 'Kimindir? Seçin.']);
        $this->machines->rewrite($machine, [...array_fill_keys(['number', 'owner', 'note'], null), ...$data, 'is_own' => $data['is_own'] === '1'], fn (array $card) => $this->guardVersion($request, $machine, $card));

        return redirect()->route('machines.show', $id)->with('success', 'Kart saxlanıldı.');
    }

    public function destroy(int $id)
    {
        // A second press finds nothing, and that is just what was asked for.
        if ($machine = Machine::find($id)) {
            $this->machines->drop($machine);
        }

        return redirect()->route('machines')->with('success', 'Kart silindi.');
    }
}
