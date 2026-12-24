@extends('layout')
@section('title', 'İş qrafiki')
@section('content')
@php([$none, $delay] = [$schedule->tasks->isEmpty(), $schedule->delay()])
<p class="crumb"><a href="{{ route('projects.show', $project->id) }}">{{ $project->title() }}</a></p>
<div class="head"><h1>İş qrafiki</h1>@if ($edits && ! $none)<div class="actions">@if ($changed)<a class="btn" href="{{ route('schedule.review', $project->id) }}">Qrafiki təsdiqlə</a>@endif

<a class="btn {{ $changed ? 'quiet' : '' }}" href="{{ route('schedule.create', $project->id) }}">İş əlavə et</a><a class="btn quiet" href="{{ route('schedule.load', $project->id) }}">Excel ilə yüklə</a></div>@endif</div>
@if ($none)<p class="empty">Hələ iş qrafiki yoxdur.{{ $edits ? ' Smetanın işlərinin nə vaxt başlayıb nə vaxt bitəcəyini yazın. Hamısını birdən Excel cədvəlində doldurmaq da olar. Sistem gecikən işi göstərəcək və materialı nə vaxt almaq lazım olduğunu hesablayacaq.' : ' Onu layihə rəhbəri tərtib edir.' }}</p>
@if ($edits)<div class="actions" style="margin-top:14px"><a class="btn" href="{{ route('schedule.create', $project->id) }}">İş əlavə et</a><a class="btn quiet" href="{{ route('schedule.load', $project->id) }}">Excel ilə yüklə</a></div>@endif
@else
@if ($changed)<p class="note warning">{{ $changed }} işin yeni həcmi və ya tarixi təsdiq gözləyir.{{ $schedule->works->isEmpty() ? ' Qrafik təsdiqlənəndən sonra sistem gecikməni və alış günlərini hesablayacaq.' : ' O vaxta qədər əvvəlki plan qüvvədədir.' }}</p>@endif
@if ($problems)<div class="note warning">Smeta dəyişib, qrafiki ona uyğunlaşdırın:<ul>@foreach (array_slice($problems, 0, 10) as $problem)<li><a href="{{ $problem->url }}">{{ $problem->text }}</a></li>@endforeach</ul>@if (count($problems) > 10)və daha {{ count($problems) - 10 }}@endif</div>@endif
@if ($schedule->works->isNotEmpty())<dl class="sums small"><div><dt>Plan üzrə son gün</dt><dd>{{ $schedule->endsOn()?->format('d.m.Y') ?? '–' }}</dd></div>
<div><dt>Gözlənilən son gün</dt><dd class="{{ $delay ? 'loss' : '' }}">{{ $schedule->expectedOn()?->format('d.m.Y') ?? '–' }}@if ($delay) <span class="partial">{{ $delay }} iş günü gec</span>@endif</dd></div>
<div><dt>Plandan geri qalan iş</dt><dd class="{{ $schedule->late()->isNotEmpty() ? 'loss' : '' }}">{{ $schedule->late()->count() }}</dd></div>
<div><dt>Bitmiş iş</dt><dd>{{ $schedule->works->filter->isDone()->count() }} / {{ $schedule->works->count() }}</dd></div></dl>@endif
<nav class="tabs" aria-label="Qrafikin görünüşləri">@foreach (App\Http\Controllers\ScheduleController::VIEWS as $key => $name)<a href="{{ route('schedule', $key === 'siyahi' ? $project->id : [$project->id, 'gorunus' => $key]) }}" @if ($view === $key) aria-current="page" @endif>{{ $name }}</a>@endforeach</nav>
@include("schedule.{$view}")
@endif
@endsection
