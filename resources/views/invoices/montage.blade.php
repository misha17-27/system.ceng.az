@extends('layout')
@section('title', 'Montaj əlavə et')
@section('content')
<div class="narrow"><p class="crumb"><a href="{{ $url }}">Başqa iş seç</a></p>
<h1>Montaj əlavə et</h1><p class="hint">{{ $invoice->title() }}, {{ $invoice->supplier->name }}</p>
<dl class="facts"><div><dt>Nə quraşdırılıb</dt><dd><span class="code">{{ $work->code() }}</span> {{ $work->name }}</dd></div></dl>
<form method="post" action="{{ $url }}">@csrf @include('partials.once')
<input type="hidden" name="movqe" value="{{ $work->ref() }}">
@include('partials.input', ['name' => 'quantity', 'label' => "Quraşdırılan həcm, {$work->unit}", 'hint' => 'İnvoysda həcm yoxdur, yalnız ümumi məbləğ var? Onda buraya 1, aşağıya həmin məbləği yazın.', 'extra' => ['inputmode' => 'decimal', 'autocomplete' => 'off']])
@include('partials.input', ['name' => 'price', 'label' => '1 vahid üçün qiymət, AZN', 'extra' => ['inputmode' => 'decimal', 'autocomplete' => 'off']])
<button class="btn wide">Əlavə et</button></form></div>
@endsection
