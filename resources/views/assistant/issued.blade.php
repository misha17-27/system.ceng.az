@extends('layout')
@section('title', 'Açar hazırdır')
@section('content')
<div class="narrow left"><h1>Açar hazırdır</h1>
<dl class="sums"><div><dt>{{ $key->name }}, {{ $key->expires_at->format('d.m.Y') }} tarixinədək işləyir</dt><dd class="secret">{{ $text }}</dd></div></dl>
<p class="note warning">Bu açar yalnız bir dəfə göstərilir. Onu indi köçürün və Claude-a yapışdırın. Açarı heç kimə verməyin.</p>
<h2>İndi Claude proqramını qoşun</h2></div>
@include('assistant.steps')
<p class="actions"><a class="btn" href="{{ route('assistant') }}">Hazırdır</a></p>
@endsection
