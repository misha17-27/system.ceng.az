@extends('layout')
@php($new = ! $contract->exists)
@section('title', $new ? 'Müqavilə' : 'Müqaviləni düzəlt')
@section('content')
<p class="crumb"><a href="{{ $new ? $project->url() : route('contracts.show', $project->id) }}">{{ $new ? $project->title() : $contract->title() }}</a></p>
<div class="narrow"><h1>{{ $new ? 'Müqavilə' : 'Müqaviləni düzəlt' }}</h1>
@if ($expected !== null)<p class="note">{{ $contract->offer_id || $project->tender?->offer_id ? "Sifarişçinin qəbul etdiyi təklif (versiya {$project->tender->offer->version})" : ($new ? 'Layihənin smetaları' : 'Layihənin smetaları (müqavilə günü)') }}: <strong>{{ azn($expected) }} AZN</strong></p>@endif
<form method="post" action="{{ $new ? route('contracts.create', $project->id) : route('contracts.edit', $project->id) }}" enctype="multipart/form-data">@csrf
@if ($new)@include('partials.once')@else @method('put')@include('partials.mark')@endif
@include('partials.input', ['name' => 'number', 'label' => 'Müqavilənin nömrəsi', 'value' => $contract->number, 'extra' => ['maxlength' => 60]])
@include('partials.input', ['name' => 'dated_on', 'label' => 'İmzalanma tarixi', 'type' => 'date', 'value' => $contract->dated_on?->format('Y-m-d'), 'extra' => ['max' => today()->format('Y-m-d')]])
@php($changed = ! $new && $contract->approvedChanges->isNotEmpty())
@include('partials.input', ['name' => 'amount', 'label' => $changed ? 'Müqavilənin ilkin məbləği, AZN' : 'Müqavilənin məbləği, AZN', 'value' => $contract->amount === null ? '' : box($contract->amount), 'extra' => ['inputmode' => 'decimal', 'autocomplete' => 'off'],
  'hint' => $changed ? 'İmzalanan ilk məbləği düzəldirsiniz. Təsdiqlənmiş dəyişikliklərlə birlikdə indi '.azn($contract->sum()).' AZN-dir.' : null])
@if ($expected !== null)@include('partials.input', ['name' => 'difference_reason', 'label' => 'Məbləğ fərqlidirsə, səbəbi', 'textRows' => 2, 'value' => $contract->difference_reason, 'optional' => true, 'extra' => ['maxlength' => 300], 'hint' => 'Müqavilənin məbləği yuxarıdakı rəqəmdən fərqlidirsə, mütləq yazılır.'])@endif
@include('partials.input', ['name' => 'vat', 'label' => 'Qiymətlər', 'value' => $contract->vat, 'options' => ['' => 'Seçin'] + App\Models\Estimate::VAT])
@include('partials.input', ['name' => 'starts_on', 'label' => 'İşin başlanğıcı', 'type' => 'date', 'value' => $contract->starts_on?->format('Y-m-d')])
@include('partials.input', ['name' => 'ends_on', 'label' => $changed ? 'İşin ilkin sonu' : 'İşin sonu', 'type' => 'date', 'value' => $contract->ends_on?->format('Y-m-d'),
  'hint' => $changed ? "İmzalanan ilk tarixi düzəldirsiniz. Təsdiqlənmiş dəyişikliklərlə birlikdə son gün indi {$contract->endsOn()->format('d.m.Y')}." : null])
@include('partials.input', ['name' => 'payment_terms', 'label' => 'Ödəniş şərtləri', 'textRows' => 3, 'value' => $contract->payment_terms, 'optional' => true, 'extra' => ['maxlength' => 1000], 'hint' => 'Məsələn: hər ayın aktı üzrə 10 gün ərzində.'])
@include('partials.input', ['name' => 'advance', 'label' => 'Avans, AZN', 'value' => box($contract->advance), 'optional' => true, 'extra' => ['inputmode' => 'decimal', 'autocomplete' => 'off']])
@include('partials.input', ['name' => 'retention', 'label' => 'Tutulma, %', 'value' => box($contract->retention), 'optional' => true, 'extra' => ['inputmode' => 'decimal', 'autocomplete' => 'off'], 'hint' => 'Sifarişçi hər ödənişdən saxlayırsa.'])
@include('partials.input', ['name' => 'manager_id', 'label' => 'Layihə rəhbəri', 'value' => $contract->manager_id, 'options' => ['' => 'Seçin'] + $managers->mapWithKeys(fn ($person) => [$person->id => "{$person->full_name}, {$person->roleNames()}"])->all()])
<h2 style="margin-top:32px">Sifarişçi</h2><p class="hint">Müqavilədə olduğu kimi yazın. Sonra sifarişçinin kartı dəyişsə də, bunlar dəyişməyəcək.</p>
@include('partials.input', ['name' => 'customer_name', 'label' => 'Rəsmi ad', 'value' => $contract->customer_name, 'extra' => ['maxlength' => 200]])
@include('partials.input', ['name' => 'customer_voen', 'label' => 'VÖEN', 'value' => $contract->customer_voen, 'optional' => true, 'extra' => ['maxlength' => 20]])
@include('partials.input', ['name' => 'customer_address', 'label' => 'Ünvan', 'value' => $contract->customer_address, 'optional' => true, 'extra' => ['maxlength' => 250]])
@include('partials.input', ['name' => 'representative', 'label' => 'Müqaviləni imzalayan nümayəndə', 'value' => $contract->representative, 'optional' => true, 'extra' => ['maxlength' => 200]])
@if ($new)@include('partials.input', ['name' => 'file', 'label' => 'İmzalanmış müqavilə', 'type' => 'file', 'optional' => true, 'extra' => ['accept' => 'image/jpeg,image/png,application/pdf'], 'hint' => 'JPG, PNG və ya PDF, ən çox 10 MB. Sonra da əlavə etmək olar.'])
@else @include('partials.input', ['name' => 'reason', 'label' => 'Nəyi və niyə düzəldirsiniz?', 'textRows' => 2, 'extra' => ['maxlength' => 300], 'hint' => 'Əvvəlki məlumat jurnalda qalacaq.'])@endif
<div class="actions"><button class="btn">{{ $new ? 'Müqaviləni saxla' : 'Düzəlişi saxla' }}</button><a class="btn quiet" href="{{ $new ? $project->url() : route('contracts.show', $project->id) }}">Geri</a></div></form></div>
@endsection
