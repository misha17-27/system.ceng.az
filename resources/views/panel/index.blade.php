@extends('layout')
@section('title', 'Rəhbər paneli')
@section('content')
@include('partials.tabs')
<div class="head"><h1>{{ $closed ? 'Bağlanmış layihələr' : 'Rəhbər paneli' }}</h1>@if ($closed)<a class="btn quiet" href="{{ route('panel') }}">Açıq layihələr</a>@elseif ($closedCount)<a class="btn quiet" href="{{ route('panel', ['hal' => 'bagli']) }}">Bağlanmış layihələr: {{ $closedCount }}</a>@endif</div>
@if ($panels->isEmpty() && $panels->onFirstPage())<p class="empty">{{ $closed ? 'Bağlanmış layihə yoxdur.' : 'Açıq layihə yoxdur. Layihə yaradanda onun rəqəmləri burada görünəcək.' }}</p>@else
<p class="hint">Rəqəmin üstünə basın: hansı əməliyyatlardan yarandığı açılacaq. Məbləğlər AZN ilədir.</p>
<table class="grid panel"><thead><tr><th>Layihə</th>@foreach (App\Support\Control\Panel::FIGURES as $name)<th class="n">{{ $name }}</th>@endforeach</tr></thead><tbody>
@foreach ($panels as $panel)<tr><td class="what"><strong><a href="{{ route('projects.show', $panel->project->id) }}">{{ $panel->project->name }}</a></strong><span class="hint"><span class="code">{{ $panel->project->code }}</span> {{ $panel->project::STATUSES[$panel->project->status] }}</span></td>
@foreach (App\Support\Control\Panel::FIGURES as $what => $name)<td class="n" data-l="{{ $name }}"><span class="fig"><a href="{{ $panel->url($what) }}">@include('panel.figure')</a>@if ($below = $panel->below($what))<span class="hint">{{ $below }}</span>@endif
@if ($what === 'muqavile')@include('panel.changes')@endif</span></td>@endforeach</tr>@endforeach</tbody></table>
@include('partials.pages', ['list' => $panels, 'back' => 'Əvvəlki səhifə', 'next' => 'Növbəti səhifə'])@endif
@endsection
