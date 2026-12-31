@extends('layout')
@section('title', 'Rəhbər paneli')
@section('content')
<div class="head"><h1>{{ $closed ? 'Bağlanmış layihələr' : 'Rəhbər paneli' }}</h1>@if ($closed)<a class="btn quiet" href="{{ route('panel') }}">Açıq layihələr</a>@elseif ($closedCount)<a class="btn quiet" href="{{ route('panel', ['hal' => 'bagli']) }}">Bağlanmış layihələr: {{ $closedCount }}</a>@endif</div>
@if ($panels->isEmpty() && $panels->onFirstPage())<p class="empty">{{ $closed ? 'Bağlanmış layihə yoxdur.' : 'Açıq layihə yoxdur. Layihə yaradanda onun rəqəmləri burada görünəcək.' }}</p>@else
<p class="hint">Rəqəmin üstünə basın: hansı əməliyyatlardan yarandığı açılacaq. Məbləğlər AZN ilədir.</p>
<table class="grid panel"><thead><tr><th>Layihə</th>@foreach (App\Support\Control\Panel::FIGURES as $name)<th class="n">{{ $name }}</th>@endforeach<th class="n">Dəyişikliklər</th></tr></thead><tbody>
@foreach ($panels as $panel)<tr><td class="what"><strong><a href="{{ route('projects.show', $panel->project->id) }}">{{ $panel->project->name }}</a></strong><span class="hint"><span class="code">{{ $panel->project->code }}</span> {{ $panel->project::STATUSES[$panel->project->status] }}</span></td>
@foreach (App\Support\Control\Panel::FIGURES as $what => $name)<td class="n" data-l="{{ $name }}"><a href="{{ route('panel.show', [$panel->project->id, $what]) }}">@include('panel.figure')</a></td>@endforeach
{{-- No figure of the project itself: until somebody has agreed to it, none of the others counts it in. --}}
<td class="n" data-l="Dəyişikliklər"><a href="{{ route('changes', $panel->project->id) }}">@include('panel.changes', ['waiting' => $changes[$panel->project->id] ?? null])</a></td></tr>@endforeach</tbody></table>
@include('partials.pages', ['list' => $panels, 'back' => 'Əvvəlki səhifə', 'next' => 'Növbəti səhifə'])@endif
@endsection
