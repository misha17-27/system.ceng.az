@extends('layout')
@section('title', 'Jurnal')
@section('content')
<h1>Jurnal</h1><p class="hint">Son 200 əməliyyat</p>
@foreach ($entries as $entry)<div class="row"><strong>{{ $entry->text }}</strong><span class="hint">{{ collect([$entry->user?->full_name, $entry->project?->title()])->filter()->implode(', ') }}</span><span class="hint">{{ $entry->created_at->format('d.m.Y H:i') }}</span></div>@endforeach
@endsection
