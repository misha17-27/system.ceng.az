@if ($warnings->isNotEmpty())<section style="margin-top:0"><h2>Diqqət tələb edir</h2>
@foreach ($warnings as $warning)<a class="row" href="{{ route('schedule.show', $warning->work->task->id) }}"><strong>{{ $warning->title }}</strong><span class="hint">{{ $warning->risk }}<br>Məsul: {{ $warning->work->task->responsible->full_name }}</span>
@if ($warning->material)<span class="tag {{ $warning->isProblem ? 'loss' : 'preparing' }}">{{ $warning->isDelay() ? 'Gec gələcək' : ($warning->isProblem ? 'Alış vaxtı keçib' : 'Alınmalıdır') }}</span>@else @include('schedule.state', ['state' => $warning->work->state()])@endif</a>
@endforeach
@if ($left)<p class="hint">Daha {{ $left }} xəbərdarlıq var: işlər aşağıdakı siyahıda, materiallar “Materiallar” səhifəsindədir.</p>@endif</section>@endif
@if ($edits && $schedule->delayed()->isNotEmpty())<section @if ($warnings->isNotEmpty()) style="margin-top:20px" @else style="margin-top:0" @endif><p>İş indiki kimi getsə, qrafik {{ $schedule->expectedOn()->format('d.m.Y') }} tarixində bitəcək. Sistem gecikən və onlardan asılı işlərin yeni tarixlərini hazırlaya bilər, siz onları yoxlayıb təsdiqləyirsiniz.</p>
<form method="post" action="{{ route('schedule.prepare', $project->id) }}">@csrf<button class="btn quiet">Yeni tarixləri hazırla</button></form></section>@endif
<section @if ($warnings->isEmpty()) style="margin-top:0" @endif><h2>İşlər</h2>
@if ($filter || $schedule->tasks->count() > 10)@include('partials.filter', ['saves' => false, 'sites' => $project->sites, 'only' => 'Yalnız plandan geri qalan işlər'])@endif
@forelse ($tasks->groupBy(fn ($task) => $task->line->site_id) as $list)@php($site = $list->first()->line->site)<h3 style="margin:22px 0 8px;color:var(--navy);font-size:1.05rem"><span class="code">{{ $site->code }}</span> {{ $site->name }}</h3>
@foreach ($list as $task)@php($work = $schedule->works->get($task->id))<a class="row" href="{{ route('schedule.show', $task->id) }}"><strong>{{ $task->title }}</strong><span class="hint">
@if ($work){{ $task::days($task->starts_on, $task->ends_on) }}, {{ qty($task->quantity) }} {{ $task->line->unit }}@if ($work->done->isPositive() && ! $work->isDone()), görülüb: {{ qty($work->done) }} {{ $task->line->unit }} ({{ qty($work->progress()) }}%)@endif @if ($work->delay())<br><span class="loss">gözlənilən bitmə: {{ $work->endsOn()->format('d.m.Y') }}</span>@endif @endif
@if ($task->isChanged() && $edits)@if ($work)<br>@endif{{ $task->is_leaving ? 'Qrafikdən çıxarılır' : ($work ? 'Yeni: ' : '').$task::days($task->wanted('starts_on'), $task->wanted('ends_on')).', '.qty($task->wanted('quantity')).' '.$task->line->unit }}{{ $work ? ' (təsdiq gözləyir)' : '' }}@elseif (! $work){{ $task::days($task->wanted('starts_on'), $task->wanted('ends_on')) }}, {{ qty($task->wanted('quantity')) }} {{ $task->line->unit }}@endif
<br>Məsul: {{ $task->responsible->full_name }}{{ $task->executor ? ", icraçı: {$task->executor}" : '' }}</span>@include('schedule.state', ['state' => $work?->state() ?? 'draft'])</a>
@endforeach
@empty<p class="empty">{{ array_keys($filter) === ['natamam'] ? 'Plandan geri qalan iş yoxdur.' : 'Uyğun iş tapılmadı. Başqa söz yazın və ya filtri dəyişin.' }}</p>@endforelse
@include('partials.pages', ['list' => $tasks, 'back' => 'Əvvəlki işlər', 'next' => 'Növbəti işlər'])</section>
@if ($schedule->works->isNotEmpty())<p style="margin-top:28px"><a href="{{ route('schedule.versions', $project->id) }}">Qrafikin təsdiqlənmiş versiyaları</a></p>@endif
