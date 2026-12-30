@extends('layout')
@php($new = ! $work->exists)
@section('title', $new ? 'Hazırlıq işi əlavə et' : 'Hazırlıq işini düzəlt')
@section('content')
<div class="narrow"><p class="crumb"><a href="{{ $new ? route('preparations', $project->id) : route('preparations.show', $work->id) }}">{{ $new ? 'Hazırlıq işləri' : $work->title }}</a></p>
<h1>{{ $new ? 'Hazırlıq işi əlavə et' : 'Hazırlıq işini düzəlt' }}</h1><p class="hint">{{ $project->title() }}</p>
<form method="post" action="{{ $new ? route('preparations.create', $project->id) : route('preparations.edit', $work->id) }}">@csrf
@if ($new)@include('partials.once')@else @method('put')@include('partials.mark')@endif
@include('partials.input', ['name' => 'title', 'label' => 'Nə hazır olmalıdır?', 'value' => $work->title, 'extra' => ['maxlength' => 200, 'placeholder' => 'Məsələn: sahənin ətrafına hasar çəkmək']])
@include('partials.input', ['name' => 'area', 'label' => 'Hansı sahəyə aiddir?', 'value' => $work->area, 'options' => ['' => 'Seçin'] + $work::AREAS])
@include('partials.input', ['name' => 'responsible_id', 'label' => 'Məsul şəxs', 'value' => $work->responsible_id, 'options' => ['' => 'Seçin'] + $people->mapWithKeys(fn ($person) => [$person->id => "{$person->full_name}, {$person->roleNames()}"])->all()])
@include('partials.input', ['name' => 'planned_on', 'label' => 'Hansı tarixə hazır olmalıdır?', 'type' => 'date', 'value' => $work->planned_on?->format('Y-m-d'), 'extra' => $new ? ['min' => today()->format('Y-m-d')] : []])
@include('partials.input', ['name' => 'resource', 'label' => 'Tələb olunan resurs', 'optional' => true, 'value' => $work->resource, 'extra' => ['maxlength' => 300, 'placeholder' => 'Məsələn: ekskavator, 2 fəhlə, 60 m hasar']])
@if ($costs)@include('partials.input', ['name' => 'cost', 'label' => 'Xərc, AZN', 'optional' => true, 'value' => box($work->cost), 'extra' => ['inputmode' => 'decimal', 'autocomplete' => 'off'], 'hint' => 'Təxmini məbləğ. Bilmirsinizsə, boş saxlayın. Ödənilən pul “Əlavə xərclər” bölməsində yazılır.'])@endif
<button class="btn wide">{{ $new ? 'Əlavə et' : 'Yadda saxla' }}</button></form></div>
@endsection
