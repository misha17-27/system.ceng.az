@extends('layout')
@section('title', $title)
@section('content')
<p class="crumb"><a href="{{ $back }}">{{ $backText }}</a></p><h1>{{ $title }}</h1>
<div>@forelse ($projects as $project)<a class="row" href="{{ $to($project) }}"><strong><span class="code">{{ $project->code }}</span> {{ $project->name }}</strong><span class="hint">{{ $project->address }}</span></a>
@empty<p class="empty">Sizin açıq layihəniz yoxdur.</p>@endforelse</div>
@endsection
