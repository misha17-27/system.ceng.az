@extends('layout')
@php($new = ! $product->exists)
@section('title', $new ? 'Başqa variant' : 'Variantı düzəlt')
@section('content')
<div class="narrow"><p class="crumb"><a href="{{ route('approvals.show', $approval->id) }}">{{ $approval->title() }}</a></p>
<h1>{{ $new ? 'Başqa variant təklif et' : 'Variantı düzəlt' }}</h1><p>Sifarişçi variantlardan birini seçəcək.</p>
<form method="post" action="{{ $new ? route('approvals.option', $approval->id) : route('approvals.option.edit', [$approval->id, $product->id]) }}">@csrf
@if ($new)@include('partials.once')@else @method('put')<input type="hidden" name="version" value="{{ $version }}">@endif
@include('approvals.describe', ['unit' => $approval->unit()])
<button class="btn wide">{{ $new ? 'Əlavə et' : 'Yadda saxla' }}</button></form></div>
@endsection
