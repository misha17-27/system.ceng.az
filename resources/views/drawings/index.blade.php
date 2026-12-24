@extends('layout')
@section('title', 'Cizgilər')
@section('content')
<p class="crumb"><a href="{{ route('check', $project->id) }}">Cizgi ilə yoxlama</a></p>
<h1>Cizgilər və spesifikasiyalar</h1><p class="hint">{{ $project->title() }}</p>
@foreach ($drawings as $drawing)<a class="row" href="{{ route('drawings.show', $drawing->id) }}"><strong>{{ $drawing->title() }}</strong><span class="hint">{{ collect([$drawing::KINDS[$drawing->kind], $drawing->dated_on?->format('d.m.Y'), $drawing->lines_count ? "{$drawing->lines_count} həcm" : null])->filter()->implode(', ') }}<br>{{ $drawing->user->full_name }}, {{ $drawing->created_at->format('d.m.Y') }}</span>@include('drawings.state')</a>
@endforeach
@if ($drawings->isEmpty())<p class="empty">Hələ cizgi yoxdur.{{ $edits ? ' Sifarişçinin göndərdiyi cizgiləri və spesifikasiyaları aşağıda yükləyin.' : '' }}</p>@endif
@include('partials.pages', ['list' => $drawings, 'back' => 'Əvvəlki səhifə', 'next' => 'Növbəti səhifə'])
@if ($edits)@php($wrong = collect($errors->get('files*'))->flatten()->unique())
<section id="yukle"><h2>Yeni sənəd yüklə</h2>
<form class="narrow left" style="margin-bottom:0" method="post" enctype="multipart/form-data">@csrf @include('partials.once')
<div class="field @if ($wrong->isNotEmpty()) bad @endif"><label for="files">Fayllar</label><input id="files" type="file" name="files[]" multiple required accept=".pdf,.docx,.xlsx,.dwg,.jpg,.jpeg,.png"><div class="hint">PDF, DWG, DOCX, XLSX, JPG və ya PNG. Hər biri ən çox {{ $megabytes }} MB, bir dəfəyə {{ $files }} fayla qədər. Sənədin adı faylın adından götürüləcək.</div>
@foreach ($wrong as $message)<p class="wrong" role="alert">{{ $message }}</p>@endforeach @if ($errors->any())<p class="wrong">Heç bir fayl yüklənmədi. Faylları yenidən seçin.</p>@endif</div>
@include('partials.input', ['name' => 'kind', 'label' => 'Bu nədir?', 'options' => App\Models\Drawing::KINDS, 'value' => 'drawing'])
@include('partials.input', ['name' => 'dated_on', 'label' => 'Sənədin tarixi', 'type' => 'date', 'optional' => true])
<button class="btn {{ $drawings->isEmpty() ? '' : 'quiet' }}">Yüklə</button></form>
@unless ($drawings->isEmpty())<p class="hint">Bir cizginin yeni versiyasını buradan yükləməyin: həmin sənədi açın və “Yeni versiya” düyməsini basın.</p>@endunless</section>@endif
@endsection
