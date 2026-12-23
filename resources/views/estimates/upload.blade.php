@extends('layout')
@section('title', 'Smeta yüklə')
@section('content')
<div class="narrow"><p class="crumb"><a href="{{ route('projects.show', $project->id) }}">{{ $project->title() }}</a></p><h1>Smeta yüklə</h1>
<p>Smeta yalnız bizim Excel şablonunda qəbul edilir. Bir fayl bir smetadır.</p>
<p><a class="btn quiet" href="{{ route('estimates.template') }}">Boş şablonu yüklə</a></p>
<form method="post" enctype="multipart/form-data">@csrf
@include('partials.input', ['name' => 'file', 'label' => 'Smeta faylı (.xlsx)', 'type' => 'file', 'extra' => ['accept' => '.xlsx']])
<button class="btn">Yoxla</button></form>
<p class="hint">Fayl əvvəlcə yoxlanılır. Siz təsdiq edənə qədər heç nə saxlanılmır.</p></div>
@endsection
