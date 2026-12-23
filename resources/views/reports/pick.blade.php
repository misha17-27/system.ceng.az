@extends('layout')
@section('title', $title)
@section('content')
<p class="crumb"><a href="{{ route('reports.show', $report->id) }}">{{ $report->title() }}</a></p>
<h1>{{ $title }}</h1><p>{{ $intro }}</p>
<form class="filter one" method="get" role="search"><input name="q" value="{{ $query }}" placeholder="Ad, kod və ya marka" aria-label="Axtarış"><button class="btn">Axtar</button></form>
@foreach ($items as $item)
<a class="row" href="{{ $url }}?movqe={{ $item->ref() }}"><strong><span class="code">{{ $item->code() }}</span> {{ $item->name }}</strong><span class="hint">{{ $item->hint() }}</span><b>{{ $beside[$item->ref()] }}</b></a>
@endforeach
@if ($items->isEmpty())<p class="empty">{{ $query === '' ? $empty : 'Uyğun mövqe tapılmadı. Başqa söz yazın.' }}</p>
@elseif ($total > $items->count())<p class="hint">{{ $total }} mövqedən ilk {{ $items->count() }}-si göstərilir. Tapmaq üçün adını yazın.</p>@endif
@endsection
