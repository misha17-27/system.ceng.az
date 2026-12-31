@extends('layout')
@section('title', 'Smetanın yeni versiyası')
@section('content')
<div class="narrow"><p class="crumb"><a href="{{ route('estimates.show', $estimate->id) }}">{{ $project->code }}, smeta {{ $estimate->number }}</a></p><h1>Smetanın yeni versiyası</h1>
<p>Hazırkı smetanı Excel-də götürün, dəyişin və bura yükləyin. Sifarişçi yeni smeta göndəribsə, onu bizim şablonda yükləyin.</p>
<p><a class="btn quiet" href="{{ route('estimates.excel', $estimate->id) }}">Hazırkı smetanı Excel-də götür</a></p>
@if ($draft)<p class="note">Yarımçıq müqayisə var: {{ $draft->filename }}, {{ $draft->created_at->format('d.m.Y H:i') }}. <a href="{{ route('estimates.compare', $estimate->id) }}">Davam et</a></p>@endif
<form method="post" enctype="multipart/form-data">@csrf
@include('partials.input', ['name' => 'file', 'label' => 'Yeni smeta faylı (.xlsx)', 'type' => 'file', 'extra' => ['accept' => '.xlsx']])
<button class="btn">Müqayisə et</button></form>
<ul class="hint"><li>Əvvəlcə fərqlər göstəriləcək. Siz təsdiq edənə qədər heç nə dəyişmir.</li>
<li>Hazırkı smeta əvvəlki versiya kimi qalacaq. Sifariş, qəbul və hesabatlar itmir.</li>
<li>Faylda qiymət xanası boşdursa, hazırkı qiymət qalır.</li>
@if ($agreed)<li>Müqavilə var, ona görə əvvəlki mövqelərin satış qiyməti dəyişmir.</li>@endif
@if ($frozen)<li>Faylda başqa həcm, yeni və ya çıxarılan mövqe olsa, smeta dəyişmir: bu fərqlərdən dəyişiklik sorğusu açılır. Ad, nömrə, alış və işçilik qiymətləri isə yeni versiya kimi saxlanılır.</li>@endif
@if ($estimate->isHandmade())<li>Bu smeta əl ilə yazılıb. Fayl saxlanılandan sonra mövqelər yalnız Excel faylı ilə dəyişəcək.</li>@endif</ul></div>
@endsection
