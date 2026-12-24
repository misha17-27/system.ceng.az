@extends('layout')
@section('title', 'Sənədi düzəlt')
@section('content')
<div class="narrow"><p class="crumb"><a href="{{ route('drawings.show', $drawing->id) }}">{{ $drawing->title() }}</a></p><h1>Sənədi düzəlt</h1>
<form method="post">@csrf @method('put')<input type="hidden" name="version" value="{{ $version }}">
@include('partials.input', ['name' => 'name', 'label' => 'Sənədin adı', 'value' => $drawing->name, 'extra' => ['maxlength' => 200]])
@include('partials.input', ['name' => 'kind', 'label' => 'Bu nədir?', 'options' => $drawing::KINDS, 'value' => $drawing->kind])
@include('partials.input', ['name' => 'dated_on', 'label' => 'Sənədin tarixi', 'type' => 'date', 'optional' => true, 'value' => $drawing->dated_on?->format('Y-m-d')])
@include('partials.input', ['name' => 'note', 'label' => 'Qeyd', 'textRows' => 2, 'optional' => true, 'value' => $drawing->note, 'extra' => ['maxlength' => 300]])
<button class="btn wide">Yadda saxla</button></form></div>
@endsection
