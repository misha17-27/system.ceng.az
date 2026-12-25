@extends('layout')
@section('title', 'Sorğuya düzəliş')
@section('content')
<div class="narrow"><p class="crumb"><a href="{{ route('approvals.show', $approval->id) }}">{{ $approval->title() }}</a></p>
<h1>{{ $item->name }}</h1><p class="hint"><span class="code">{{ $item->code() }}</span> {{ $item->hint() }}</p>
<form method="post" action="{{ route('approvals.edit', $approval->id) }}">@csrf @method('put')<input type="hidden" name="version" value="{{ $version }}">
@include('approvals.fields')
<button class="btn wide">Yadda saxla</button></form></div>
@endsection
