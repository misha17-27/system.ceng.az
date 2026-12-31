@extends('layout')
@php($new = ! $change->exists)
@section('title', $new ? 'Yeni dəyişiklik' : 'Dəyişikliyi düzəlt')
@section('content')
@php($wrong = collect([...$errors->get('files'), ...collect($errors->get('files.*'))->flatten()])->unique())
<div class="narrow"><p class="crumb"><a href="{{ $new ? route('changes', $project->id) : route('changes.show', $change->id) }}">{{ $new ? $project->title() : $change->title() }}</a></p><h1>{{ $new ? 'Yeni dəyişiklik' : 'Dəyişikliyi düzəlt' }}</h1>
@if ($new)<p>Müqavilədə olmayan işi və ya başqa həcmi, qiyməti, müddəti burada yazın. Məbləği və günləri yazmaq lazım deyil: onlar sonra hesablanacaq.</p>@endif
@if ($said)<p class="note">Sorğuya bu özü yazılacaq: {{ implode('; ', $said) }}.</p>@endif
<form method="post" action="{{ $new ? route('changes.create', $project->id) : route('changes.edit', $change->id) }}" enctype="multipart/form-data">@csrf
@if ($new)@include('partials.once')<input type="hidden" name="source" value="{{ old('source', $change->source) }}">@else @method('put')@include('partials.mark')@endif
@include('partials.input', ['name' => 'what', 'label' => 'Nə dəyişir və niyə?', 'textRows' => 4, 'value' => $change->what, 'extra' => ['maxlength' => 1000, 'placeholder' => 'Məsələn: sifarişçi ikinci mərtəbədə daha 40 m² kafel istəyir'], 'hint' => 'Bunu sifarişçi də oxuyacaq: alış qiyməti yazmayın.'])
@if ($buildings->count() > 1)@include('partials.input', ['name' => 'site_id', 'label' => 'Harada?', 'value' => $change->site_id, 'options' => ['' => 'Bütün layihə'] + $buildings->mapWithKeys(fn ($site) => [$site->id => "{$site->code} {$site->name}"])->all()])@endif
@include('partials.input', ['name' => 'asked_by', 'label' => 'Kim istəyib?', 'value' => $change->asked_by, 'options' => ['' => 'Seçin'] + $change::ASKED_BY, 'extra' => ['required' => 'required']])
@include('partials.input', ['name' => 'done_quantity', 'label' => 'İş artıq görülübsə, nə qədər?', 'optional' => true, 'value' => box($change->done_quantity), 'extra' => ['inputmode' => 'decimal', 'autocomplete' => 'off'], 'hint' => 'Hələ görülməyibsə, boş saxlayın.'])
@include('partials.input', ['name' => 'done_unit', 'label' => 'Ölçü vahidi', 'optional' => true, 'value' => $change->done_unit, 'extra' => ['maxlength' => 20, 'placeholder' => 'Məsələn: m², m³, ədəd']])
<div class="field @if ($wrong->isNotEmpty()) bad @endif"><label for="files">Foto və ya sənəd <span class="hint">istəyə bağlı</span></label><input id="files" type="file" name="files[]" multiple accept=".jpg,.jpeg,.png,.pdf,.docx,.xlsx,.dwg"><div class="hint">Yerin fotosu, sifarişçinin məktubu, ölçülər. Bir neçə fayl seçmək olar, hər biri ən çox 10 MB. İş artıq görülübsə, onun fotosu və ya ölçü sənədi lazımdır. Alış qiyməti yazılan sənədi qoymayın.@if ($errors->any())<br>Fayl seçmişdinizsə, onu yenidən seçin.@endif</div>
@foreach ($wrong as $message)<p class="wrong" role="alert">{{ $message }}</p>@endforeach</div>
<button class="btn wide">{{ $new ? 'Göndər' : 'Yadda saxla' }}</button></form></div>
@endsection
