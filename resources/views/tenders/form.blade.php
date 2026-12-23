@extends('layout')
@php($new = ! $project->exists)
@section('title', $new ? 'Yeni tender' : 'Tenderi düzəlt')
@section('content')
<p class="crumb"><a href="{{ $new ? route('tenders') : route('tenders.show', $project->id) }}">{{ $new ? 'Tenderlər' : $project->title() }}</a></p>
<div class="narrow"><h1>{{ $new ? 'Yeni tender' : 'Tenderi düzəlt' }}</h1>
<form method="post" action="{{ $new ? route('tenders.create') : route('tenders.edit', $project->id) }}">@csrf
@if ($new)@include('partials.once')@else @method('put')<input type="hidden" name="version" value="{{ $version }}">@endif
@include('partials.input', ['name' => 'name', 'label' => 'Obyektin adı', 'value' => $project->name, 'extra' => ['maxlength' => 200]])
@include('partials.input', ['name' => 'customer_id', 'label' => 'Sifarişçi', 'value' => $project->customer_id, 'options' => ['' => 'Seçin'] + $customers->all(), 'hint' => 'Siyahıda yoxdursa, əvvəlcə “Sifarişçilər” bölməsində əlavə edin.'])
@include('partials.input', ['name' => 'representative', 'label' => 'Sifarişçinin nümayəndəsi', 'value' => $tender->representative, 'optional' => true, 'extra' => ['maxlength' => 200], 'hint' => 'Ad, vəzifə və telefon.'])
@include('partials.input', ['name' => 'address', 'label' => 'Obyektin ünvanı', 'value' => $project->address, 'optional' => true, 'extra' => ['maxlength' => 250]])
@include('partials.input', ['name' => 'number', 'label' => 'Tender nömrəsi', 'value' => $tender->number, 'optional' => true, 'extra' => ['maxlength' => 60], 'hint' => 'Dövlət sifarişçisi üçün mütləq yazılır. Özəl sifarişdə boş qala bilər.'])
@include('partials.input', ['name' => 'due_on', 'label' => 'Təklifin son tarixi', 'type' => 'date', 'value' => $tender->due_on?->format('Y-m-d'), 'optional' => true, 'hint' => 'Məsul şəxsə 7, 3 və 1 gün qalmış, bir də son gün bildiriş gələcək.'])
@include('partials.input', ['name' => 'responsible_id', 'label' => 'Məsul şəxs', 'value' => $tender->responsible_id ?? auth()->id(), 'options' => ['' => 'Seçin'] + $people->mapWithKeys(fn ($person) => [$person->id => "{$person->full_name}, {$person->roleNames()}"])->all()])
<div class="actions"><button class="btn">{{ $new ? 'Tender yarat' : 'Yadda saxla' }}</button><a class="btn quiet" href="{{ $new ? route('tenders') : route('tenders.show', $project->id) }}">Geri</a></div></form></div>
@endsection
