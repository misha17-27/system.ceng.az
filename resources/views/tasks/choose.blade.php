@extends('layout')
@section('title', 'Yeni tapşırıq')
@section('content')
<p class="crumb"><a href="{{ route('tasks') }}">Tapşırıqlar</a></p><h1>Hansı layihə üzrə?</h1>
<div>@forelse ($projects as $project)<a class="row" href="{{ route('tasks.create', $project->id) }}"><strong>{{ $project->name }}</strong><span class="hint">{{ $project->code }}</span></a>
@empty<p class="empty">Açıq layihə yoxdur. Tapşırıq vermək üçün əvvəlcə layihə yaradın.</p>@endforelse</div>
@endsection
