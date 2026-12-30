@extends('layout')
@section('title', 'Layihələr')
@section('content')
<h1>{{ auth()->user()->isOutsider() ? 'Layihələr' : 'Sifarişçinin kabineti' }}</h1>
<div class="cards">@forelse ($projects as $project)<a class="card" href="{{ route('cabinet.show', $project->id) }}"><span class="code">{{ $project->code }}</span><span class="tag {{ $project->status }}">{{ $project::STATUSES[$project->status] }}</span><h2>{{ $project->name }}</h2><p class="hint">{{ $project->address }}</p>@if ($count = $asked->get($project->id))<span class="tag loss plain">{{ $count }} material təsdiq gözləyir</span>@endif @if ($count = $changes->get($project->id))<span class="tag loss plain">{{ $count }} müqavilə dəyişikliyi cavab gözləyir</span>@endif</a>
@empty<div class="empty"><h2>Hələ layihə yoxdur</h2><p>Sizə layihə təyin ediləndə burada görünəcək.</p></div>@endforelse</div>
@endsection
