@extends('layout')
@section('title', 'Yeni hesab')
@section('content')
<div class="narrow"><p class="crumb"><a href="{{ route('cash') }}">Kassa və bank</a></p><h1>Yeni hesab</h1>
<form method="post" action="{{ route('cash.account') }}">@csrf @include('partials.once')
@include('partials.input', ['name' => 'name', 'label' => 'Hesabın adı', 'hint' => 'Məsələn: Ofis kassası. Bank hesabının nömrəsini yazmayın.', 'extra' => ['maxlength' => 100]])
@include('partials.input', ['name' => 'kind', 'label' => 'Kassa, yoxsa bank?', 'options' => ['' => 'Seçin'] + App\Models\Account::KINDS])
@include('partials.input', ['name' => 'opening_balance', 'label' => 'İndi hesabda nə qədər pul var, AZN?', 'hint' => 'Pul yoxdursa, 0 yazın.', 'extra' => ['inputmode' => 'decimal', 'autocomplete' => 'off']])
@include('partials.input', ['name' => 'opened_on', 'label' => 'Bu qalıq hansı tarix üçündür?', 'type' => 'date', 'value' => today()->format('Y-m-d'), 'hint' => 'Əməliyyatlar bu tarixdən yazılır. Sonra dəyişmir.', 'extra' => ['max' => today()->format('Y-m-d')]])
<button class="btn wide">Hesabı aç</button></form></div>
@endsection
