<?php

namespace App\Http\Controllers;

use App\Models\Accrual;
use App\Support\Labour\Salary;
use App\Support\Labour\SalaryRows;
use App\Support\Notices;
use App\Support\Text;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** "Maaşlar": what everybody has earned in a month, confirmed by one button. */
class SalaryController extends Controller
{
    public function show(Request $request, int $id)
    {
        $project = $this->project($request, $id);
        Notices::seen($request->user(), "salaries:{$id}");
        [$open, $months, $typed] = [Salary::open($project->id), Salary::months($project->id), $this->month($this->word($request, 'ay'))];
        // Whoever comes without a month finds the last one that waits for him.
        $month = $typed !== null && in_array($typed->format('Y-m-d'), $months, true) ? $typed : Carbon::parse($open[0] ?? $months[0] ?? today()->startOfMonth());
        $salaries = Salary::of($project->id, $month);
        $name = fn (string $first) => Accrual::monthName((int) substr($first, 5, 2), (int) substr($first, 0, 4));

        return view('salaries.show', [
            'project' => $project, 'month' => $month, 'title' => $name($month->format('Y-m-d')), 'list' => new SalaryRows($salaries, $month), 'version' => Salary::version($salaries),
            'months' => array_combine(array_map(fn (string $first) => substr($first, 0, 7), $months), array_map($name, $months)),
            'others' => array_diff($open, [$month->format('Y-m-d')]), 'edits' => $request->user()->approvesReports() && ! $project->isClosed(),
        ]);
    }

    /** "2026-12". Null if it is no month, or one that has not come yet. */
    private function month(string $typed): ?Carbon
    {
        return validator(['ay' => "{$typed}-01"], ['ay' => self::DAY.'|before_or_equal:today'])->passes() ? Carbon::parse("{$typed}-01") : null;
    }

    public function confirm(Request $request, int $id, Salary $salary)
    {
        [$project, $month] = [$this->openProject($request, $id), $this->month($this->word($request, 'ay')) ?? abort(404)];
        $data = $request->validate(['ticked' => 'nullable|array', 'ticked.*' => 'integer|digits_between:1,15', 'version' => 'nullable|string'], ['ticked.*.*' => 'Siyahıdan seçin.']);
        $result = $salary->confirm($project, $request->user(), $month, array_map(intval(...), $data['ticked'] ?? []), $request->boolean('unmarked'), $data['version'] ?? '');

        return redirect()->route('salaries', [$project->id, 'ay' => $month->format('Y-m')])->with(array_filter([
            'success' => match (true) {
                $result->done > 0 => Accrual::monthName($month->month, $month->year)." üzrə {$result->done} hesablama təsdiqləndi.",
                default => $result->left === [] ? 'Təsdiqlənəcək heç nə qalmayıb.' : null,
            },
            'warning' => $result->left === [] ? null : 'Təsdiqlənmədi: '.Text::some($result->left, 10).'.',
        ]));
    }
}
