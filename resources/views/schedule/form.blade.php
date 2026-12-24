@extends('layout')
@php($new = ! $task->exists)
@section('title', $new ? 'Qrafikə iş əlavə et' : 'İşi düzəlt')
@section('content')
@php($day = fn (string $field) => $task->wanted($field)?->format('Y-m-d'))
<div class="narrow"><p class="crumb"><a href="{{ $new ? route('schedule.create', $project->id) : route('schedule.show', $task->id) }}">{{ $new ? 'Başqa mövqe seç' : $task->title }}</a></p>
<h1>{{ $new ? 'Qrafikə iş əlavə et' : 'İşi düzəlt' }}</h1><p class="hint"><span class="code">{{ $line->code() }}</span> {{ $line->name }}<br>Smetada: {{ qty($line->plan()) }} {{ $line->unit }}. {{ $new ? 'Hələ qrafikə yazılmayıb' : 'Bu işə ən çox yazmaq olar' }}: {{ qty($left) }} {{ $line->unit }}.</p>
@if ($done->isPositive())<p class="note">Artıq görülüb, amma qrafikdə yoxdur: {{ qty($done) }} {{ $line->unit }}. Bütün həcmi və ya yalnız qalan hissəni yaza bilərsiniz: sistem görülən işi nəzərə alacaq.</p>@endif
@if ($new && $left->isZero())<p class="note warning">Bu mövqenin bütün həcmi artıq qrafikdədir. Onu bölmək üçün əvvəlcə mövcud işin həcmini azaldın.</p>@endif
<form method="post" action="{{ $new ? route('schedule.create', $project->id) : route('schedule.edit', $task->id) }}">@csrf
@if ($new)@include('partials.once')<input type="hidden" name="movqe" value="{{ $line->ref() }}">@else @method('put')<input type="hidden" name="version" value="{{ $version }}">@endif
@include('partials.input', ['name' => 'title', 'label' => 'İşin adı', 'value' => $task->title ?? $line->name, 'extra' => ['maxlength' => 300], 'hint' => 'Mövqeni bölürsünüzsə, hansı hissə olduğunu yazın. Məsələn: 1-ci mərtəbə.'])
@include('partials.input', ['name' => 'quantity', 'label' => "Həcm, {$line->unit}", 'value' => $new ? ($left->isZero() ? '' : box($left)) : box($task->wanted('quantity')), 'extra' => ['inputmode' => 'decimal', 'autocomplete' => 'off']])
@include('partials.input', ['name' => 'starts_on', 'label' => 'Nə vaxt başlayır?', 'type' => 'date', 'value' => $day('starts_on')])
@include('partials.input', ['name' => 'ends_on', 'label' => 'Nə vaxt bitir?', 'type' => 'date', 'value' => $day('ends_on'), 'hint' => 'İş günləri: bazar ertəsindən şənbəyə qədər.'])
@include('partials.input', ['name' => 'responsible_id', 'label' => 'Məsul şəxs', 'value' => $task->responsible_id, 'options' => ['' => 'Seçin'] + $people->mapWithKeys(fn ($person) => [$person->id => "{$person->full_name}, {$person->roleNames()}"])->all()])
@include('partials.input', ['name' => 'executor', 'label' => 'İcraçı', 'optional' => true, 'value' => $task->executor, 'extra' => ['maxlength' => 150, 'placeholder' => 'Məsələn: Əliyevin briqadası']])
@include('partials.input', ['name' => 'resource', 'label' => 'Tələb olunan resurs', 'optional' => true, 'value' => $task->resource, 'extra' => ['maxlength' => 300, 'placeholder' => 'Məsələn: 6 usta, iskele']])
@if ($new && $line->kind !== 'work')@include('partials.input', ['name' => 'delivery_days', 'label' => 'Material neçə iş gününə gəlir?', 'optional' => true, 'extra' => ['inputmode' => 'numeric', 'autocomplete' => 'off'], 'hint' => 'Sifarişdən çatdırılmaya qədər. Sistem buna görə son alış gününü hesablayır. Bilmirsinizsə, boş saxlayın.'])@endif
<button class="btn wide">{{ $new ? 'Əlavə et' : 'Yadda saxla' }}</button></form></div>
@endsection
