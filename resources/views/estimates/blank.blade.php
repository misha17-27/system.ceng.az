@extends('layout')
@php($new = ! $estimate->exists)
@section('title', $new ? 'Smetanı əl ilə yaz' : 'Smeta '.$estimate->number)
@section('content')
<div class="narrow"><p class="crumb"><a href="{{ $new ? $project->url() : route('estimates.show', $estimate->id) }}">{{ $new ? $project->title() : "Smeta {$estimate->number}" }}</a></p><h1>{{ $new ? 'Smetanı əl ilə yaz' : 'Smetaya düzəliş' }}</h1>
@if ($new)<p>Sifarişçinin smetası yoxdursa, işləri və materialları burada özünüz yazın. Əvvəlcə smetaya nömrə verin.</p>@endif
<form method="post" action="{{ $new ? route('estimates.blank', $project->id) : route('estimates.edit', $estimate->id) }}">@csrf @if ($new) @include('partials.once') @else @method('put')<input type="hidden" name="version" value="{{ $version }}">@endif
@include('partials.input', ['name' => 'number', 'label' => 'Smetanın nömrəsi', 'value' => $estimate->number, 'extra' => ['maxlength' => 60]])
@include('partials.input', ['name' => 'dated_on', 'label' => 'Tarix', 'type' => 'date', 'value' => $estimate->dated_on?->format('Y-m-d'), 'optional' => true])
@include('partials.input', ['name' => 'vat', 'label' => 'Qiymətlər', 'value' => $estimate->vat, 'options' => ['' => 'Seçin'] + App\Models\Estimate::VAT])
<div class="actions"><button class="btn">{{ $new ? 'Davam et' : 'Yadda saxla' }}</button><a class="btn quiet" href="{{ $new ? $project->url() : route('estimates.show', $estimate->id) }}">Geri</a></div></form></div>
@endsection
