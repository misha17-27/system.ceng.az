@extends('layout')
@php($new = ! $site->exists)
@section('title', $new ? 'Yeni bina' : 'Binanın adı')
@section('content')
<div class="narrow"><p class="crumb"><a href="{{ $project->url() }}">{{ $project->title() }}</a></p><h1>{{ $new ? 'Yeni bina və ya sahə' : 'Binanın və ya sahənin adı' }}</h1>
<form method="post">@csrf
@if ($new) @include('partials.input', ['name' => 'code', 'label' => 'Kod', 'hint' => 'Məsələn: B01. Sonra dəyişmir.'])
@else @method('put')<input type="hidden" name="version" value="{{ $version }}"><p class="field">Kod: <span class="code">{{ $site->code }}</span></p>@endif
@include('partials.input', ['name' => 'name', 'label' => 'Ad', 'value' => $site->name, 'hint' => $new ? null : 'Yeni ad bütün səhifələrdə görünəcək. Təsdiqlənmiş qiymət təklifində əvvəlki ad qalacaq.'])
<div class="actions"><button class="btn">{{ $new ? 'Əlavə et' : 'Yadda saxla' }}</button><a class="btn quiet" href="{{ $project->url() }}">Geri</a></div></form></div>
@endsection
