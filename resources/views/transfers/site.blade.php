@extends('layout')
@section('title', 'Başqa binaya ver')
@section('content')
<p class="crumb"><a href="{{ route('stock.item', [$project->id, $item->ref()]) }}">{{ $item->code() }} {{ $item->name }}</a></p>
<h1>Başqa binaya ver</h1><p>Material haraya verilir?</p>
@foreach ($sites as $site)<a class="row" href="{{ $url }}?hara={{ urlencode($site->code) }}"><strong><span class="code">{{ $site->code }}</span> {{ $site->name }}</strong><span class="hint">{{ $site->id === $item->site_id ? 'Material burada başqa mövqeyə keçir' : '' }}</span></a>@endforeach
@endsection
