@extends('layout')
@section('title', 'Texnika')
@section('content')
@include('partials.tabs')
<h1>Texnika</h1>
<form class="filter one" method="get" role="search"><input name="q" value="{{ $query }}" placeholder="Növü, nömrəsi və ya sahibi" aria-label="Axtarış"><button class="btn">Axtar</button>@if ($query !== '')<a class="btn quiet" href="{{ route('machines') }}">Təmizlə</a>@endif</form>
<div>@forelse ($machines as $machine)<a class="row" href="{{ route('machines.show', $machine->id) }}"><strong>{{ $machine->title() }}</strong><span class="hint">{{ $machine->whose($last->get($machine->id)) }}</span><span>{{ $places[$machine->id] ?? $machine::NOWHERE }}</span></a>
@empty @if ($machines->onFirstPage())<p class="empty">{{ $query === '' ? 'Hələ texnika yoxdur. Layihədə “Texnika gəldi” düyməsini basın.' : 'Heç nə tapılmadı. Başqa söz və ya nömrənin bir hissəsini yazın.' }}</p>@endif @endforelse</div>
@include('partials.pages', ['list' => $machines, 'back' => 'Əvvəlki səhifə', 'next' => 'Növbəti səhifə'])
@endsection
