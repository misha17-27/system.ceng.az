@extends('layout')
@section('title', 'Kartı düzəlt')
@section('content')
<div class="narrow"><p class="crumb"><a href="{{ route('performers.show', $performer->id) }}">{{ $performer->name }}</a></p><h1>Kartı düzəlt</h1>
<form method="post" action="{{ route('performers.edit', $performer->id) }}">@csrf @method('put')@include('partials.mark')
@include('partials.input', ['name' => 'name', 'label' => 'Ad', 'value' => $performer->name, 'extra' => ['maxlength' => 150]])
@include('partials.input', ['name' => 'kind', 'label' => 'Kimdir?', 'value' => $performer->kind, 'options' => $performer::KINDS, 'hint' => 'Kim invoys göndərirsə, o təchizatçıdır və burada yazılmır.'])
@include('partials.input', ['name' => 'phone', 'label' => 'Telefon', 'type' => 'tel', 'value' => $performer->phone, 'optional' => true, 'extra' => ['maxlength' => 40]])
@include('partials.input', ['name' => 'speciality', 'label' => 'İxtisas', 'value' => $performer->speciality, 'optional' => true, 'hint' => 'Məsələn: suvaqçı, elektrik', 'extra' => ['maxlength' => 150]])
@if ($crews->isNotEmpty())@include('partials.input', ['name' => 'crew_id', 'label' => 'Hansı briqadadadır?', 'value' => $performer->crew_id, 'options' => ['' => 'Heç birində'] + $crews->all(), 'hint' => 'Yalnız usta üçün. Haqqı briqadaya yox, ona ayrıca hesablanır.'])@endif
@include('partials.input', ['name' => 'note', 'label' => 'Qeyd', 'value' => $performer->note, 'optional' => true, 'extra' => ['maxlength' => 300]])
<div class="actions"><button class="btn">Yadda saxla</button><a class="btn quiet" href="{{ route('performers.show', $performer->id) }}">Geri</a></div></form></div>
@endsection
