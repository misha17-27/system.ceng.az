@extends('layout')
@php($new = ! $visit->exists)
@section('title', $new ? 'Əraziyə baxış yaz' : 'Baxışı düzəlt')
@section('content')
<div class="narrow"><p class="crumb"><a href="{{ $new ? route('preparations', $project->id).'#baxis' : route('visits.show', $visit->id) }}">{{ $new ? $project->title() : $visit->title() }}</a></p><h1>{{ $new ? 'Əraziyə baxış yaz' : 'Baxışı düzəlt' }}</h1>
<form method="post" action="{{ $new ? route('visits.create', $project->id) : route('visits.edit', $visit->id) }}">@csrf
@if ($new)@include('partials.once')@else @method('put')<input type="hidden" name="version" value="{{ $version }}">@endif
@include('partials.input', ['name' => 'dated_on', 'label' => 'Baxış tarixi', 'type' => 'date', 'value' => ($visit->dated_on ?? today())->format('Y-m-d'), 'extra' => ['max' => today()->format('Y-m-d')]])
@include('partials.input', ['name' => 'participants', 'label' => 'İştirakçılar', 'textRows' => 2, 'value' => $visit->participants, 'extra' => ['maxlength' => 500, 'placeholder' => 'Məsələn: Əli Həsənov (bizdən), Rəşad Quliyev (sifarişçidən)']])
@include('partials.input', ['name' => 'state', 'label' => 'Obyektin vəziyyəti', 'textRows' => 4, 'value' => $visit->state, 'extra' => ['maxlength' => 3000, 'placeholder' => 'Məsələn: köhnə tikili sökülməyib, torpaq quru, elektrik dirəyi 30 m aralıdadır']])
@include('partials.input', ['name' => 'access_limits', 'label' => 'Giriş məhdudiyyətləri', 'textRows' => 3, 'optional' => true, 'value' => $visit->access_limits, 'extra' => ['maxlength' => 3000, 'placeholder' => 'Məsələn: böyük maşın yalnız saat 22:00-dan sonra girə bilər']])
@include('partials.input', ['name' => 'measurements', 'label' => 'İlkin ölçülər', 'textRows' => 3, 'optional' => true, 'value' => $visit->measurements, 'extra' => ['maxlength' => 3000, 'placeholder' => 'Məsələn: sahə 24 × 12 m, giriş qapısı 3,5 m']])
@if ($new)<p class="hint">Fotoları və aşkar edilən əlavə işləri növbəti səhifədə yazacaqsınız.</p>@endif
<button class="btn wide">{{ $new ? 'Baxışı yaz' : 'Yadda saxla' }}</button></form></div>
@endsection
