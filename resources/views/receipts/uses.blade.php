@extends('layout')
@section('title', 'Dərhal istifadə')
@section('content')
@php($item = $line->item())
<div class="narrow"><p class="crumb"><a href="{{ route('receipts.show', $receipt->id) }}">{{ $receipt->title() }}</a></p>
<h1>Dərhal istifadə olunub</h1><p><strong>{{ $item->name }}</strong><br><span class="hint"><span class="code">{{ $item->code() }}</span> {{ $item->hint() }}</span></p>
<p>Material gələn kimi istifadə olunubsa, nə qədər olduğunu yazın. Qalan hissə anbara yazılacaq.</p>
<dl class="sums small"><div><dt>Gəlib</dt><dd>{{ qty($line->quantity) }} {{ $item->unit }}</dd></div></dl>
<form method="post" action="{{ route('receipts.uses', [$receipt->id, $line->id]) }}">@csrf
@foreach ($sites as $site)@include('partials.cell', ['key' => "rows.{$site->id}", 'label' => "{$site->name}, {$item->unit}", 'value' => box($used[$site->id] ?? null)])@endforeach
<button class="btn wide">Yadda saxla</button></form></div>
@endsection
