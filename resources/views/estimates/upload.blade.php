@extends('layout')
@section('title', 'Smeta yüklə')
@section('content')
<div class="narrow"><p class="crumb"><a href="{{ $project->url() }}">{{ $project->title() }}</a></p><h1>Smeta yüklə</h1>
<p>Smeta yalnız bizim Excel şablonunda qəbul edilir. Bir fayl bir smetadır.</p>
@if ($project->isTender())<p>Tenderdə satış qiymətləri boş qala bilər: onları sonra qiymət təklifində yazacaqsınız. Sifarişçinin öz faylını tenderin səhifəsində “Fayllar” bölməsinə əlavə edin.</p>@endif
@if ($estimates->isNotEmpty())<p class="note warning">Bu layihədə artıq smeta var. Sifarişçi onu dəyişibsə, faylı burada yox, “Yeni versiya” ilə yükləyin: @foreach ($estimates as $estimate)<a href="{{ route('estimates.renew', $estimate->id) }}">Smeta {{ $estimate->number }}</a>{{ $loop->last ? '.' : ', ' }}@endforeach</p>@endif
<p><a class="btn quiet" href="{{ route('estimates.template') }}">Boş şablonu yüklə</a></p>
<form method="post" enctype="multipart/form-data">@csrf
@include('partials.input', ['name' => 'file', 'label' => 'Smeta faylı (.xlsx)', 'type' => 'file', 'extra' => ['accept' => '.xlsx']])
<button class="btn">Yoxla</button></form>
<p class="hint">Fayl əvvəlcə yoxlanılır. Siz təsdiq edənə qədər heç nə saxlanılmır.</p></div>
@endsection
