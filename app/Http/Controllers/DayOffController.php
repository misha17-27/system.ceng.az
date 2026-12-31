<?php

namespace App\Http\Controllers;

use App\Models\DayOff;
use App\Support\Labour\DaysOff;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** "İstirahət günləri": holidays of the company, leave and illness of one person. */
class DayOffController extends Controller
{
    public function __construct(private DaysOff $daysOff) {}

    /** What is going on and what comes next stands first, all of it. What is over grows with the years. */
    public function index(Request $request)
    {
        $today = today()->format('Y-m-d');

        return view('days-off.index', [
            'whom' => DaysOff::whom($request->user()),
            'coming' => DaysOff::visibleTo($request->user())->where('ends_on', '>=', $today)->orderBy('starts_on')->orderBy('id')->get(),
            'past' => DaysOff::visibleTo($request->user())->where('ends_on', '<', $today)->orderByDesc('starts_on')->orderByDesc('id')->simplePaginate(self::PAGE, pageName: 'sehife')->fragment('kecmis'),
        ]);
    }

    public function store(Request $request)
    {
        $isHoliday = $request->input('kind') === 'holiday';
        $data = $request->validate([
            'kind' => ['required', Rule::in(array_keys(DayOff::KINDS))],
            'whose' => [Rule::excludeIf(! in_array($request->input('kind'), array_keys(DayOff::KINDS), true)), $isHoliday ? 'prohibited' : 'required', ...$isHoliday ? [] : [Rule::in(array_keys(Arr::collapse(DaysOff::whom($request->user()))))]],
            'starts_on' => 'required|'.self::DAY,
            'ends_on' => 'nullable|'.self::DAY.'|after_or_equal:starts_on', 'name' => 'nullable|string|max:150', 'form_key' => 'required|uuid',
        ], [
            'kind.*' => 'Nə olduğunu seçin: bayram, məzuniyyət, yoxsa xəstəlik?', 'whose.required' => $request->input('kind') === 'illness' ? 'Kim xəstədir? Siyahıdan seçin.' : 'Kim məzuniyyətdədir? Siyahıdan seçin.', 'whose.in' => 'Siyahıdan seçin.',
            'whose.prohibited' => 'Bayram bütün şirkət üçündür. Burada “Bütün şirkət” seçin. Bir adam istirahət edirsə, yuxarıda məzuniyyəti və ya xəstəliyi qeyd edin.',
            'starts_on.required' => 'İlk günü yazın.', 'ends_on.after_or_equal' => 'Son gün ilk gündən əvvəl ola bilməz.',
        ]);
        $data = [...$data, 'whose' => $data['whose'] ?? null, 'ends_on' => $data['ends_on'] ?? $data['starts_on'], 'name' => $data['name'] ?? null];
        if (Carbon::parse($data['starts_on'])->addYear()->lte($data['ends_on'])) {
            throw ValidationException::withMessages(['ends_on' => 'Bir dəfəyə ən çox bir il yazmaq olar. Tarixləri yoxlayın.']);
        }
        $off = $this->daysOff->create($request->user(), $data);

        return redirect()->route('days-off')->with('success', "Yazıldı: {$off->said()}, {$off->period()}.");
    }

    public function destroy(Request $request, int $id)
    {
        // A second press finds nothing, and that is just what was asked for.
        if ($off = DayOff::find($id)) {
            $this->daysOff->drop(DaysOff::visibleTo($request->user())->findOrFail($off->id));
        }

        return $this->toPart(route('days-off'), 'siyahi')->with('success', 'Silindi.');
    }
}
