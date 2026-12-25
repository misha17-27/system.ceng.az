@if ($works->isEmpty())<p class="empty">Diaqram qrafik təsdiqlənəndən sonra görünəcək.</p>
@else
<p class="keys"><span><i class="plan"></i> Qüvvədə olan plan</span><span><i class="base"></i> İlkin plan</span><span><i class="fact"></i> Faktiki</span><span><i class="over"></i> Gözlənilən gecikmə</span><span><i class="now"></i> Bu gün</span></p>
<div class="gantt"><div class="scale" aria-hidden="true">@foreach ($chart->months() as $one)<i style="{{ $chart->at($one->day) }}">{{ $one->name }}</i>@endforeach<i class="now" style="{{ $chart->at(today()) }}"></i></div>
@foreach ($works as $work)@php($task = $work->task)<a href="{{ route('schedule.show', $task->id) }}"><span><strong><span class="code">{{ $task->line->code() }}</span> {{ $task->title }}</strong><span class="hint">{{ $task::days($task->starts_on, $task->ends_on) }}, <span class="{{ $work->isLate() ? 'loss' : '' }}">{{ mb_strtolower(App\Models\ScheduleTask::STATES[$work->state()]) }}</span>@if ($work->delay()), gözlənilən bitmə: {{ $work->endsOn()->format('d.m.Y') }}@endif</span></span>
<span class="track" aria-hidden="true"><i class="base" style="{{ $chart->bar($task->first_starts_on, $task->first_ends_on) }}"></i><i class="plan" style="{{ $chart->bar($task->starts_on, $task->ends_on) }}"></i>@if ($work->delay())<i class="over" style="{{ $chart->bar($task->ends_on->copy()->addDay(), $work->endsOn()) }}"></i>@endif @if ($work->begunOn())<i class="fact" style="{{ $chart->bar($work->begunOn(), $work->finishedOn() ?? today()) }}"></i>@endif</span></a>
@endforeach</div>
@include('partials.pages', ['list' => $works, 'back' => 'Əvvəlki işlər', 'next' => 'Növbəti işlər'])
@endif
