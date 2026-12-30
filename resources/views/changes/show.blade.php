@extends('layout')
@section('title', $change->title())
@section('content')
{{-- Every part stands in a file of its own and is shown to whoever may see it. --}}
<p class="crumb"><a href="{{ route('changes', $project->id) }}">Müqavilə dəyişiklikləri</a></p>
<div class="head"><div><h1>{{ $change->title() }}</h1><p class="hint"><a href="{{ route('projects.show', $project->id) }}">{{ $project->title() }}</a>. Yazıb: {{ $change->user->full_name }}, {{ $change->created_at->format('d.m.Y') }}</p></div>@include('partials.status', ['status' => $change->status, 'names' => $change::STATUSES])</div>
@include('changes.turn')
@include('changes.about')
@include('changes.sums')
@include('changes.rows')
@include('changes.works')
@include('changes.surplus')
@include('changes.answers')
@include('changes.files')
@include('changes.aftermath')
@include('changes.actions')
@endsection
