<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\Control\Control;
use App\Support\Control\Duties;
use App\Support\Control\Mark;
use App\Support\Control\Score;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class ControlController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $check = $this->checkPeriod($period = $this->period($request));
        $day = Duties::lastWorkday();
        [$expected, $missing] = Control::reportsOn($user, $day);

        return view('control.index', [
            'day' => Carbon::parse($day), 'expected' => $expected, 'missing' => $missing, 'abandoned' => Control::abandoned(User::where('is_active', false), $user->visibleProjects())->sortBy('until'), 'late' => Control::lateTasks($user), 'unready' => Control::latePreparations($user), 'schedules' => Control::lateSchedules($user), 'approvals' => Control::lateApprovals($user), 'changes' => Control::lateChanges($user), 'waiting' => Control::waitingRequests($user), 'returned' => Control::returnedReports($user),
            'period' => $period, 'rows' => $check->fails() ? null : Control::rows($user, $period['bas'], $period['son']),
        ])->withErrors($check);
    }

    public function show(Request $request, int $id)
    {
        return $this->score($request, Control::person($request->user(), $id));
    }

    /** Everybody sees the own score, and from what it comes: also whoever has no project at the moment. */
    public function mine(Request $request)
    {
        return $this->score($request, $request->user(), isOwn: true);
    }

    /** The score counts all projects of the person. Of those that the viewer does not see the page gets nothing but a number. */
    private function score(Request $request, User $person, bool $isOwn = false)
    {
        $check = $this->checkPeriod($period = $this->period($request));
        $score = $check->fails() ? null : Score::of([$person->id], $period['bas'], $period['son'])[$person->id];
        $marks = collect($score?->marks);
        $projects = $request->user()->visibleProjects()->whereIntegerInRaw('projects.id', $marks->pluck('projectId')->filter()->unique())->get()->keyBy('id');
        [$known, $elsewhere] = $marks->partition(fn (Mark $mark) => $mark->projectId === null || $projects->has($mark->projectId));
        $list = fn (string $page, callable $isIn) => (object) ['marks' => $this->paged($known->filter($isIn), $page)->fragment($page), 'elsewhere' => $elsewhere->filter($isIn)->count()];

        return view('control.person', [
            'person' => $person, 'isOwn' => $isOwn, 'period' => $period, 'score' => $score, 'projects' => $projects,
            'lowered' => $list('azaldan', fn (Mark $mark) => $mark->halves < 2), 'inTime' => $list('vaxtinda', fn (Mark $mark) => $mark->halves === 2),
        ])->withErrors($check);
    }
}
