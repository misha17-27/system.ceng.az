@extends('layout')
@section('title', 'Jurnal')
@section('content')
@include('partials.tabs')
<h1>Jurnal</h1>
@foreach ($entries as $entry)<div class="row"><strong>{{ $entry->text }}</strong><span class="hint">{{ collect([$entry->user?->full_name, $entry->project?->title()])->filter()->implode(', ') }}</span><span class="hint">{{ $entry->created_at->format('d.m.Y H:i') }}</span></div>@endforeach
@include('partials.pages', ['list' => $entries])
@endsection
