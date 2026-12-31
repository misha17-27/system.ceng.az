@extends('layout')
@section('title', 'Hansı binaya aiddir?')
@section('content')
<p class="crumb"><a href="{{ $url }}">Geri</a></p>
<h1>Hansı binaya aiddir?</h1><p>Haqqın aid olduğu binanı seçin. Məbləği növbəti səhifədə yazacaqsınız.</p>
@foreach ($sites as $site)<a class="row" href="{{ $url }}?bina={{ urlencode($site->code) }}"><strong><span class="code">{{ $site->code }}</span> {{ $site->name }}</strong></a>@endforeach
@endsection
