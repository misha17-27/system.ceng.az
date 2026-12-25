<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\Control\Control;
use App\Support\Control\Duties;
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
            'day' => Carbon::parse($day), 'expected' => $expected, 'missing' => $missing, 'abandoned' => Control::abandoned(User::where('is_active', false), $user->visibleProjects())->sortBy('until'), 'late' => Control::lateTasks($user), 'unready' => Control::latePreparations($user), 'schedules' => Control::lateSchedules($user), 'approvals' => Control::lateApprovals($user), 'waiting' => Control::waitingRequests($user), 'returned' => Control::returnedReports($user),
            'period' => $period, 'rows' => $check->fails() ? null : Control::work($user, $period['bas'], $period['son']),
        ])->withErrors($check);
    }

    public function show(Request $request, int $id)
    {
        $period = $this->period($request);
        if ($this->checkPeriod($period)->fails()) {
            return redirect()->route('control', $period);
        }

        return view('control.person', ['row' => Control::work($request->user(), $period['bas'], $period['son'], $id)->first() ?? abort(404), 'period' => $period]);
    }
}
