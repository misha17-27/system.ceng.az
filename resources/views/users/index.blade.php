@extends('layout')
@section('title', 'Əməkdaşlar')
@section('content')
@include('partials.tabs')
<div class="head"><h1>Əməkdaşlar</h1><a class="btn" href="{{ route('users.create') }}">Yeni əməkdaş</a></div>
@foreach ($people as $person)
@php($tag = auth()->user()->canEditUser($person) ? 'a' : 'div')
<{{ $tag }} class="row" @if ($tag === 'a') href="{{ route('users.edit', $person) }}" @endif>
<strong>{{ $person->full_name }}</strong><span class="hint">{{ $person->username }}, {{ $person->roleNames() }}</span>
@if (! $person->is_active)<span class="tag closed">Deaktiv</span>@elseif ($person->seesCosts())<span class="tag active">Qiymətləri görür</span>@endif
</{{ $tag }}>
@endforeach
@endsection
