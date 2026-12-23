@extends('layout')
@section('title', 'Tapşırıqlar')
@section('content')
@include('partials.tabs')
@php($gives = auth()->user()->editsTasks())
<div class="head"><h1>Tapşırıqlar</h1>@if ($gives)<a class="btn" href="{{ $chosen && ! $chosen->isClosed() ? route('tasks.create', $chosen->id) : route('tasks.choose') }}">Yeni tapşırıq</a>@endif</div>
@if ($projects->count() > 1)<form class="filter one" method="get"><select name="layihe" aria-label="Layihə"><option value="">Bütün layihələr</option>@foreach ($projects as $project)<option value="{{ $project->id }}" @selected($chosen?->id === $project->id)>{{ $project->title() }}</option>@endforeach</select>
<button class="btn quiet">Göstər</button></form>@endif
<section id="menim" style="margin-top:20px"><h2>Mənə verilən</h2>
@include('tasks.rows', ['tasks' => $mine, 'empty' => 'Sizə verilən açıq tapşırıq yoxdur.'])
@include('partials.pages', ['list' => $mine])</section>
<section id="basqa"><h2>Başqa əməkdaşlara verilən</h2>
@include('tasks.rows', ['tasks' => $others, 'who' => true, 'empty' => $gives ? 'Açıq tapşırıq yoxdur. Birinə iş vermək üçün “Yeni tapşırıq” düyməsini basın.' : 'Açıq tapşırıq yoxdur.'])
@include('partials.pages', ['list' => $others])</section>
@if ($closed->isNotEmpty() || $closed->currentPage() > 1)<section id="bagli"><h2>Bağlanmış</h2>
@include('tasks.rows', ['tasks' => $closed, 'who' => true, 'empty' => 'Daha yoxdur.'])
@include('partials.pages', ['list' => $closed])</section>@endif
@endsection
