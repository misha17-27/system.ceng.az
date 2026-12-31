@extends('layout')
@section('title', 'Ustalar və podratçılar')
@section('content')
@include('partials.tabs')
<h1>Ustalar və podratçılar</h1>
<form class="filter one" method="get" role="search"><input name="q" value="{{ $query }}" placeholder="Ad, telefon və ya ixtisas" aria-label="Axtarış"><button class="btn">Axtar</button>@if ($query !== '')<a class="btn quiet" href="{{ route('performers') }}">Təmizlə</a>@endif</form>
<div>@forelse ($performers as $performer)<a class="row" href="{{ route('performers.show', $performer->id) }}"><strong>{{ $performer->name }}</strong><span class="hint">{{ $performer->trade() }}</span><b>{{ $performer->phone }}</b></a>
@empty @if ($performers->onFirstPage())<p class="empty">{{ $query === '' ? 'Hələ heç kim yoxdur. '.App\Support\Labour\Performers::begin(auth()->user()) : 'Heç kim tapılmadı. Başqa söz və ya telefonun son rəqəmlərini yazın.' }}</p>@endif @endforelse</div>
@include('partials.pages', ['list' => $performers, 'back' => 'Əvvəlki səhifə', 'next' => 'Növbəti səhifə'])
@endsection
