@extends('layout')
@section('title', 'Smetanı əl ilə yaz')
@section('content')
<div class="narrow"><p class="crumb"><a href="{{ $project->url() }}">{{ $project->title() }}</a></p><h1>Smetanı əl ilə yaz</h1>
<p>Sifarişçinin smetası yoxdursa, işləri və materialları burada özünüz yazın. Əvvəlcə smetaya nömrə verin.</p>
<form method="post" action="{{ route('estimates.blank', $project->id) }}">@csrf
@include('partials.input', ['name' => 'number', 'label' => 'Smetanın nömrəsi', 'value' => $number, 'extra' => ['maxlength' => 60]])
@include('partials.input', ['name' => 'dated_on', 'label' => 'Tarix', 'type' => 'date', 'value' => today()->format('Y-m-d'), 'optional' => true])
@include('partials.input', ['name' => 'vat', 'label' => 'Qiymətlər', 'options' => ['' => 'Seçin'] + App\Models\Estimate::VAT])
<div class="actions"><button class="btn">Davam et</button><a class="btn quiet" href="{{ $project->url() }}">Geri</a></div></form></div>
@endsection
