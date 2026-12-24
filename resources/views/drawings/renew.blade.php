@extends('layout')
@section('title', 'Cizginin yeni versiyası')
@section('content')
@php($wrong = collect($errors->get('files*'))->flatten()->unique())
<div class="narrow"><p class="crumb"><a href="{{ route('drawings.show', $drawing->id) }}">{{ $drawing->title() }}</a></p><h1>Yeni versiya</h1>
<p>{{ $count ? "Yazdığınız {$count} həcm yeni versiyaya keçəcək: yalnız dəyişənləri düzəldəcəksiniz." : 'Sənədin yeni faylını yükləyin.' }} Əvvəlki versiya olduğu kimi qalacaq.</p>
<form method="post" enctype="multipart/form-data">@csrf @include('partials.once')
<div class="field @if ($wrong->isNotEmpty()) bad @endif"><label for="files">Yeni fayl</label><input id="files" type="file" name="files[]" required accept=".pdf,.docx,.xlsx,.dwg,.jpg,.jpeg,.png"><div class="hint">PDF, DWG, DOCX, XLSX, JPG və ya PNG, ən çox {{ $megabytes }} MB.</div>
@foreach ($wrong as $message)<p class="wrong" role="alert">{{ $message }}</p>@endforeach @if ($errors->any())<p class="wrong">Faylı yenidən seçin.</p>@endif</div>
@include('partials.input', ['name' => 'dated_on', 'label' => 'Yeni versiyanın tarixi', 'type' => 'date', 'optional' => true])
@include('partials.input', ['name' => 'note', 'label' => 'Nə dəyişib?', 'textRows' => 2, 'optional' => true, 'extra' => ['maxlength' => 300, 'placeholder' => 'Məsələn: damın sahəsi dəqiqləşdirilib']])
<button class="btn wide">Yeni versiyanı yüklə</button></form></div>
@endsection
