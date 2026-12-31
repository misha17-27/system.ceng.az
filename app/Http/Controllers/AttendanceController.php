<?php

namespace App\Http\Controllers;

use App\Models\Deal;
use App\Models\Performer;
use App\Models\Project;
use App\Support\Labour\Attendance;
use App\Support\Labour\Deals;
use App\Support\Labour\Performers;
use App\Support\Text;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** "Kim gəlib?": who is on the site today, and who was there on the days before. */
class AttendanceController extends Controller
{
    /** More people than this are a slip of the finger. */
    private const MOST = 1000;

    public function __construct(private Attendance $attendance, private Deals $deals) {}

    public function show(Request $request, int $id)
    {
        [$project, $user] = [$this->project($request, $id), $request->user()];
        $check = $this->checkDay($typed = $this->word($request, 'gun') ?: today()->format('Y-m-d'));
        if ($check->fails()) {
            return view('attendance.show', ['project' => $project, 'typed' => $typed, 'sheet' => null])->withErrors($check);
        }
        $isAll = $this->word($request, 'hami') !== '';
        $sheet = Attendance::sheet($project, $day = Carbon::parse($typed), $isAll);
        [$mine, $others] = $sheet->rows->partition(fn (object $row) => $row->terms->contains('responsible_id', $user->id));

        $page = view('attendance.show', [
            'project' => $project, 'day' => $day, 'typed' => $typed, 'sheet' => $sheet, 'names' => Performers::apart($sheet->rows->pluck('performer')), 'edits' => $user->marksWorkers() && ! $project->isClosed(), 'alike' => $this->alike($request),
            // Whoever opens the page finds his own people first.
            'lists' => array_filter($mine->isEmpty() || $others->isEmpty() ? ['' => $sheet->rows] : ['Sizin adamlarınız' => $mine, 'Digər adamlar' => $others], fn (Collection $rows) => $rows->isNotEmpty()),
            // On a day off nobody is expected, and all of them may have come: one press chooses it for everybody, and nothing is saved by it.
            'isAll' => $isAll = $isAll && $sheet->rest !== null, 'offersAll' => ! $isAll && $sheet->rest !== null && $sheet->rows->contains(fn (object $row) => $row->mark === null && $row->closed === null && $row->off === null && $row->elsewhere === null),
            // The day is saved, and of these people nobody has said anything: they came later, or the number of a crew is missing.
            'unsaid' => $sheet->count === null || $sheet->rest !== null ? collect() : $sheet->rows->filter(fn (object $row) => $row->mark === null && $row->closed === null && $row->off === null && $row->elsewhere === null)->map(fn (object $row) => $row->performer->name),
        ]);
        // A number was mistyped, and a colleague has taken its box off the list in the meantime.
        $wrong = $request->session()->get('errors')?->messages() ?? [];
        $isGone = fn (string $box) => preg_match('/^(rows|people)\.(\d+)$/D', $box, $at) && ($sheet->rows[$at[2]] ?? null)?->counts !== ($at[1] === 'people');

        return array_filter(array_keys($wrong), $isGone) === [] ? $page : $page->withErrors([...$wrong, 'project' => Attendance::CHANGED]);
    }

    /** Nobody can have come tomorrow. */
    private function checkDay(string $typed): Validator
    {
        return validator(['gun' => $typed], ['gun' => 'required|'.self::DAY.'|before_or_equal:today'], ['gun.before_or_equal' => 'Bu gün hələ gəlməyib.']);
    }

    /** Those of the same name, when the form has come back to ask whether it is one of them. */
    private function alike(Request $request): Collection
    {
        return $request->session()->get('errors')?->has('same') ? Performers::find((string) $request->old('name'), $request->old('phone'))->alike : collect();
    }

    private function page(Project $project, Carbon $day): string
    {
        return route('attendance', [$project->id, ...$day->isToday() ? [] : ['gun' => $day->format('Y-m-d')]]);
    }

    /** One form for the whole page, so that nothing that was chosen on it is lost, whichever button is pressed. */
    public function save(Request $request, int $id)
    {
        $project = $this->openProject($request, $id);
        $day = Carbon::parse($this->checkDay($this->word($request, 'gun'))->validate()['gun']);
        if ($request->input('action') === 'left') {
            return $this->left($request, $project, $day);
        }
        [$number, $whole] = ['nullable|integer|max:'.self::MOST, 'Tam rəqəm yazın. Məsələn: 6'];
        $data = $request->validate([
            'rows' => 'nullable|array', 'rows.*' => ['nullable', 'regex:/^(?:1|0\.5|0)$/D'], 'people' => 'nullable|array', 'people.*' => "{$number}|min:0", 'version' => 'nullable|string', 'form_key' => 'required|uuid',
            'name' => 'nullable|required_with:phone,came|string|max:150', 'phone' => 'nullable|string|max:40', 'performer_kind' => ['nullable', Rule::in(array_keys(Performer::KINDS))], 'came' => "{$number}|min:1", 'same' => 'nullable|string',
            // Somebody was chosen there, and then the other button was pressed: nobody would notice that he has not left.
            'left_id' => 'prohibited',
        ], [
            'rows.*.regex' => 'Siyahıdan seçin.', 'people.*.integer' => $whole, 'came.integer' => $whole, 'came.min' => 'Neçə nəfər gəlib? Yazın.', 'name.required_with' => 'Adını yazın.',
            'left_id.prohibited' => 'Çıxıbsa, “Bəli, çıxıb” düyməsini basın. Çıxmayıbsa, burada “Seçin” saxlayın.',
        ]);
        $new = blank($data['name'] ?? null) ? null : ['name' => Text::clean($data['name']), 'phone' => $data['phone'] ?? null, 'kind' => $data['performer_kind'] ?? 'person', 'same' => $data['same'] ?? null, 'people' => isset($data['came']) ? (int) $data['came'] : null, 'form_key' => $data['form_key']];
        if ($new === null && ! Deal::ofPeople()->where('project_id', $id)->inForce($day->format('Y-m-d'))->exists()) {
            throw ValidationException::withMessages(['name' => 'Gələn adamın adını yazın.']);
        }
        $came = $this->attendance->save($project, $request->user(), $day, [
            'shares' => $data['rows'] ?? [], 'people' => array_map(fn (?string $typed) => $typed === null ? null : (string) (int) $typed, $data['people'] ?? []),
        ], $new, $data['version'] ?? '');
        $count = Attendance::present($project->id, $day);

        return redirect()->to($this->page($project, $day))->with($count === null ? 'warning' : 'success', implode(' ', array_filter([
            $count === null ? "{$day->format('d.m.Y')}: heç kim qeyd olunmayıb." : "{$day->format('d.m.Y')} yadda saxlanıldı: {$count} nəfər gəlib.",
            $came === null ? null : ($came->wasRecentlyCreated ? "Siyahıya yazıldı: {$came->name}." : "Siyahıdakı kart götürüldü: {$came->said()}."),
        ])));
    }

    /** "İşdən çıxıb". What has been chosen for the others on the page is not saved by this, and it is not lost either. */
    private function left(Request $request, Project $project, Carbon $day): RedirectResponse
    {
        $data = $request->validate(['left_id' => ['required', 'integer', 'digits_between:1,15', Rule::exists('deals', 'performer_id')->where('project_id', $project->id)->whereNull('machine_id')], 'left_on' => 'required|'.self::DAY.'|before_or_equal:today'], [
            'left_id.required' => 'Kim çıxıb? Siyahıdan seçin.', 'left_on.required' => 'Son iş gününü yazın.', 'left_on.before_or_equal' => 'Bu gün hələ gəlməyib. Son iş gününü yazın.',
        ]) + $request->validate(['taken' => 'nullable|string|max:100']);
        [$performer, $last] = [Performer::findOrFail($data['left_id']), Carbon::parse($data['left_on'])];
        $isFresh = Attendance::sheet($project, $day)->version === $request->input('version');
        try {
            $isLeaving = $this->deals->leave($performer, $project, $last, $data['taken'] ?? null);
        } catch (ValidationException $refusal) {
            throw isset($refusal->errors()['day']) ? ValidationException::withMessages(['left_on' => $refusal->errors()['day'], ...Arr::only($refusal->errors(), 'taken')]) : $refusal;
        }
        $answer = redirect()->to($this->page($project, $day))->with(...$isLeaving ? ['success', "İşdən çıxıb: {$performer->name}, son iş günü {$last->format('d.m.Y')}."] : ['warning', "{$performer->name} artıq işdən çıxıb."]);

        // A colleague has saved the day in the meantime: then the page shows what he wrote.
        return $isFresh ? $answer->withInput($request->only(['rows', 'people', 'name', 'phone', 'performer_kind', 'came'])) : $answer;
    }
}
