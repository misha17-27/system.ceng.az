@extends('layout')
@section('title', 'Tapşırıqlar')
@section('content')
@include('partials.tabs')
@php($gives = auth()->user()->editsTasks())
<div class="head"><h1>Tapşırıqlar</h1><div class="actions">@if ($gives)<a class="btn" href="{{ $chosen && ! $chosen->isClosed() ? route('tasks.create', $chosen->id) : route('tasks.choose') }}">Yeni tapşırıq</a>@endif <a class="btn quiet" href="{{ route('tasks.score') }}">Mənim balım</a></div></div>
@if ($projects->count() > 1)<form class="filter one" method="get"><select name="layihe" aria-label="Layihə"><option value="">Bütün layihələr</option>@foreach ($projects as $project)<option value="{{ $project->id }}" @selected($chosen?->id === $project->id)>{{ $project->title() }}</option>@endforeach</select>
<button class="btn quiet">Göstər</button></form>@endif
@includeWhen($waiting->isNotEmpty(), 'tasks.waiting')
<section id="menim" @if ($waiting->isEmpty()) style="margin-top:20px" @endif><h2>Mənə verilən</h2>
@include('tasks.rows', ['tasks' => $mine, 'empty' => 'Sizə verilən açıq tapşırıq yoxdur.'])
@include('partials.pages', ['list' => $mine])</section>
@if ($works->isNotEmpty())<section id="hazirliq"><h2>Mənim hazırlıq işlərim</h2>
@foreach ($works as $work)<a class="row" href="{{ route('preparations.show', $work->id) }}"><strong>{{ $work->title }}</strong><span class="hint">hazır olmalıdır: {{ $work->planned_on->format('d.m.Y') }}, {{ $work->project->title() }}</span>@include('partials.status', ['status' => $work->state(), 'names' => $work::STATUSES])</a>
@endforeach</section>@endif
<section id="basqa"><h2>Başqa əməkdaşlara verilən</h2>
@include('tasks.rows', ['tasks' => $others, 'who' => true, 'empty' => $gives ? 'Açıq tapşırıq yoxdur. Birinə iş vermək üçün “Yeni tapşırıq” düyməsini basın.' : 'Açıq tapşırıq yoxdur.'])
@include('partials.pages', ['list' => $others])</section>
@if ($closed->isNotEmpty() || $closed->currentPage() > 1)<section id="bagli"><h2>Bağlanmış</h2>
@include('tasks.rows', ['tasks' => $closed, 'who' => true, 'empty' => 'Daha yoxdur.'])
@include('partials.pages', ['list' => $closed])</section>@endif
@endsection
