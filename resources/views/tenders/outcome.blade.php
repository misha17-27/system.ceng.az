@extends('layout')
@section('title', 'Tenderin nəticəsi')
@section('content')
@php($names = $offers->isEmpty() ? array_diff_key(App\Models\Tender::OUTCOMES, ['accepted' => '']) : App\Models\Tender::OUTCOMES)
<p class="crumb"><a href="{{ route('tenders.show', $project->id) }}">{{ $project->title() }}</a></p>
<div class="narrow"><h1>Tenderin nəticəsi</h1>
<form method="post" action="{{ route('tenders.outcome', $project->id) }}">@csrf
@include('partials.input', ['name' => 'outcome', 'label' => 'Nəticə', 'options' => ['' => 'Seçin'] + $names])
@if ($offers->isNotEmpty())@include('partials.input', ['name' => 'offer_id', 'label' => 'Sifarişçi hansı versiyanı qəbul edib?', 'value' => $offers->first()->id, 'options' => $offers->mapWithKeys(fn ($offer) => [$offer->id => "Versiya {$offer->version}, ".azn($offer->amount).' AZN'])->all(), 'hint' => 'Təklif qəbul edilibsə lazımdır.'])
@else<p class="hint">Təsdiqlənmiş qiymət təklifi yoxdur, ona görə “Qəbul edilib” seçmək olmaz.</p>@endif
@include('partials.input', ['name' => 'decided_on', 'label' => 'Tarix', 'type' => 'date', 'value' => today()->format('Y-m-d'), 'extra' => ['max' => today()->format('Y-m-d')]])
@include('partials.input', ['name' => 'reason', 'label' => 'Səbəb', 'textRows' => 3, 'optional' => true, 'extra' => ['maxlength' => 300], 'hint' => 'Uduzulanda və ya imtina ediləndə mütləq yazılır.'])
<div class="actions"><button class="btn">Nəticəni yaz</button><a class="btn quiet" href="{{ route('tenders.show', $project->id) }}">Geri</a></div></form></div>
@endsection
