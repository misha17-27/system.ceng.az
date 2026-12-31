@extends('layout')
@section('title', 'Kartı düzəlt')
@section('content')
@php($isOwn = (string) old('is_own', $machine->is_own ? '1' : '0'))
<div class="narrow"><p class="crumb"><a href="{{ route('machines.show', $machine->id) }}">{{ $machine->title() }}</a></p><h1>Kartı düzəlt</h1>
<form method="post" action="{{ route('machines.edit', $machine->id) }}">@csrf @method('put')@include('partials.mark')
@include('partials.input', ['name' => 'kind', 'label' => 'Nə texnikadır?', 'value' => $machine->kind, 'extra' => ['maxlength' => 150]])
@include('partials.input', ['name' => 'number', 'label' => 'Nömrəsi', 'value' => $machine->number, 'optional' => true, 'extra' => ['maxlength' => 60, 'autocomplete' => 'off'], 'hint' => 'Dövlət nömrəsi və ya bizim verdiyimiz nömrə.'])
<fieldset class="field @error('is_own') bad @enderror"><legend>Kimindir?</legend><label class="check"><input type="radio" name="is_own" value="1" @checked($isOwn === '1')> Bizimdir</label><label class="check"><input type="radio" name="is_own" value="0" @checked($isOwn === '0')> İcarəyə götürürük</label>
@error('is_own')<p class="wrong" role="alert">{{ $message }}</p>@enderror</fieldset>
@include('partials.input', ['name' => 'owner', 'label' => 'Əsl sahibi', 'value' => $machine->owner, 'optional' => true, 'extra' => ['maxlength' => 150], 'hint' => 'Yalnız icarəyə verən adam onun sahibi deyilsə, yazın. Haqqı icarəyə verənə ödənilir.'])
@include('partials.input', ['name' => 'note', 'label' => 'Qeyd', 'value' => $machine->note, 'optional' => true, 'extra' => ['maxlength' => 300]])
<div class="actions"><button class="btn">Yadda saxla</button><a class="btn quiet" href="{{ route('machines.show', $machine->id) }}">Geri</a></div></form></div>
@endsection
