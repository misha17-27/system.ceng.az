@extends('layout')
@section('title', 'Nəzarət')
@section('content')
@include('partials.tabs')
@php($days = fn ($from) => (int) $from->copy()->startOfDay()->diffInDays(today()))
<div class="head"><h1>Nəzarət</h1><a class="btn quiet" href="{{ route('days-off') }}">İstirahət günləri</a></div>
<section style="margin-top:16px"><h2>Hesabat verməyənlər, {{ $day->format('d.m.Y') }}</h2>
@forelse ($missing as $person)<a class="row" href="{{ route('control.show', $person->id) }}"><strong>{{ $person->full_name }}</strong><span class="hint">{{ $person->memberProjects->map->title()->implode(', ') }}</span><b>{{ $person->phone }}</b></a>
@empty<p class="empty">{{ $expected ? 'Həmin gün üçün hamı hesabat verib.' : 'Həmin gün üçün hesabat gözlənilmirdi. Hesabat icrada olan layihədə iş icraçısından hər iş günü gözlənilir, bayram, məzuniyyət və xəstəlik günlərindən başqa.' }}</p>@endforelse</section>
@if ($abandoned->isNotEmpty())<section><h2>Deaktiv əməkdaşlarda qalan işlər</h2>
@foreach ($abandoned as $work)@if ($loop->index === 10)<details class="more"><summary class="btn quiet">Digər işlər: {{ $loop->remaining + 1 }}</summary>@endif<a class="row" href="{{ $work->url }}"><strong>{{ $work->title }}</strong><span class="hint">{{ $work->person->full_name }}, {{ $work->kind }}, son tarix: {{ $work->until->format('d.m.Y') }}, {{ $work->project->title() }}</span><span class="tag loss">Başqasına verin</span></a>
@endforeach @if ($abandoned->count() > 10)</details>@endif</section>@endif
<section><h2>Vaxtı keçmiş tapşırıqlar</h2>
@forelse ($late as $task)<a class="row" href="{{ route('tasks.show', $task->id) }}"><strong>{{ $task->title }}</strong><span class="hint">{{ $task->assignee->full_name }}{{ $task->assignee->is_active ? '' : ', deaktiv' }}, son tarix: {{ $task->due_on->format('d.m.Y') }}, {{ $task->project->title() }}</span><span class="tag loss">{{ $days($task->due_on) }} gün gecikir</span></a>
@empty<p class="empty">Vaxtı keçmiş tapşırıq yoxdur.</p>@endforelse</section>
@if ($unready->isNotEmpty())<section><h2>Vaxtı keçmiş hazırlıq işləri</h2>
@foreach ($unready as $work)<a class="row" href="{{ route('preparations.show', $work->id) }}"><strong>{{ $work->title }}</strong><span class="hint">{{ $work->responsible->full_name }}, hazır olmalı idi: {{ $work->planned_on->format('d.m.Y') }}, {{ $work->project->title() }}</span><span class="tag loss">{{ $work->daysLate() }} gün gecikir</span></a>
@endforeach</section>@endif
@if ($schedules->isNotEmpty())<section><h2>Plandan geri qalan işlər</h2>
@foreach ($schedules as $schedule)<a class="row" href="{{ route('schedule', [$schedule->project->id, 'natamam' => 1]) }}"><strong>{{ $schedule->project->title() }}</strong><span class="hint">Plan üzrə son gün: {{ $schedule->endsOn()->format('d.m.Y') }}@if ($schedule->delay()), gözlənilən: {{ $schedule->expectedOn()->format('d.m.Y') }}@endif<br>{{ $schedule->late()->map(fn ($work) => $work->task->responsible->full_name)->unique()->sort()->take(5)->implode(', ') }}</span><span class="tag loss">{{ $schedule->late()->count() }} iş geri qalır</span></a>
@endforeach</section>@endif
@if ($approvals->isNotEmpty() || $changes->isNotEmpty())<section><h2>Sifarişçidən gecikən cavablar</h2>
@foreach ($approvals as $approval)<a class="row" href="{{ route('approvals.show', $approval->id) }}"><strong>{{ $approval->name() }}</strong><span class="hint">{{ $approval->title() }}, {{ $approval->project->title() }}. Cavab {{ $approval->decide_by->format('d.m.Y') }} tarixinə qədər lazım idi, {{ $approval->seen_at ? "sorğuya baxıb: {$approval->viewer->full_name}" : 'sifarişçi sorğunu hələ açmayıb' }}</span><span class="tag loss">{{ $days($approval->decide_by) }} gün gecikir</span></a>
@endforeach
@foreach ($changes as $change)@php($sheet = $change->lastSheet())<a class="row" href="{{ route('changes.show', $change->id) }}"><strong>{{ Str::limit($change->what, 140) }}</strong><span class="hint">{{ $change->title() }}, {{ $change->project->title() }}. Cavab {{ $sheet->answer_by->format('d.m.Y') }} tarixinə qədər lazım idi, {{ $sheet->seen_at ? "vərəqə baxıb: {$sheet->viewer->full_name}" : 'sifarişçi vərəqi hələ açmayıb' }}</span><span class="tag loss">{{ $days($sheet->answer_by) }} gün gecikir</span></a>
@endforeach</section>@endif
<section><h2>{{ App\Support\Control\Control::WAITING }} gündən çox gözləyən material sifarişləri</h2>
@forelse ($waiting as $asked)<a class="row" href="{{ route('requests.show', $asked->id) }}"><strong>{{ $asked->title() }}</strong><span class="hint">{{ $asked->user->full_name }}, göndərib: {{ $asked->sent_at->format('d.m.Y H:i') }}, {{ $asked->project->title() }}</span><span class="tag loss">{{ $days($asked->sent_at) }} gün gözləyir</span></a>
@empty<p class="empty">Çox gözləyən sifariş yoxdur.</p>@endforelse</section>
<section><h2>Geri qaytarılmış hesabatlar</h2>
@forelse ($returned as $report)<a class="row" href="{{ route('reports.show', $report->id) }}"><strong>{{ $report->title() }}</strong><span class="hint">{{ $report->user->full_name }}, {{ $report->project->title() }}. Səbəb: {{ $report->return_reason }}</span><span class="tag loss">Düzəliş gözləyir</span></a>
@empty<p class="empty">Düzəliş gözləyən hesabat yoxdur.</p>@endforelse</section>
<section id="emekdaslar"><h2>Əməkdaşlar üzrə</h2>
<form class="filter dates" method="get" action="{{ route('control') }}#emekdaslar">
@include('partials.input', ['name' => 'bas', 'label' => 'Hansı tarixdən', 'type' => 'date', 'value' => $period['bas']])
@include('partials.input', ['name' => 'son', 'label' => 'Hansı tarixə qədər', 'type' => 'date', 'value' => $period['son']])
<button class="btn">Göstər</button></form>
@if ($rows?->isEmpty())<p class="empty">Hələ əməkdaş yoxdur.</p>@elseif ($rows)
<table class="grid"><thead><tr><th>Əməkdaş</th><th class="n">Bal</th><th class="n">Hesabat verib</th><th class="n">Vaxtında görülən iş</th><th class="n">Gecikən iş</th><th class="n">Geri qaytarılan hesabat</th></tr></thead><tbody>
@foreach ($rows as $row)@php([$points, $numbers] = [$row->score->points(), $row->score->numbers()])<tr><td class="what"><strong><a href="{{ route('control.show', [$row->person->id, ...$period]) }}">{{ $row->person->full_name }}</a></strong><span class="hint">{{ $row->person->roleNames() }}@unless ($row->person->is_active), deaktiv @endunless</span></td>
<td class="n" data-l="Bal">@if ($points === null)<span class="hint">məlumat azdır</span>@else<strong>{{ $points }}</strong>@endif</td>
<td class="n" data-l="Hesabat verib"><span class="{{ $numbers['days'] ? '' : 'hint' }}">{{ $row->score->reported() }}</span></td>
<td class="n" data-l="Vaxtında görülən iş">{{ $numbers['inTime'] }}</td><td class="n" data-l="Gecikən iş"><span class="{{ $numbers['late'] ? 'loss' : '' }}">{{ $numbers['late'] }}</span></td><td class="n" data-l="Geri qaytarılan hesabat">{{ $numbers['returned'] }}</td></tr>@endforeach</tbody></table>
<p class="hint">Hesabat hər iş günü gözlənilir: bazar ertəsindən şənbəyə qədər, bayram, məzuniyyət və xəstəlik günlərindən başqa. Onu növbəti iş gününün sonuna qədər göndərmək olar, ona görə son iş gününün göndərilməmiş hesabatı hələ sayılmır.</p>@endif</section>
@endsection
