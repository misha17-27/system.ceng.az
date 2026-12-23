@extends('layout')
@section('title', 'İnvoys')
@section('content')
@php($sum = fn (?string $value) => Brick\Math\BigDecimal::of($value ?? 0)->isZero() ? '' : str_replace("\u{00A0}", '', azn($value)))
<div class="narrow"><p class="crumb"><a href="{{ $invoice->exists ? route('invoices.show', $invoice->id) : route('invoices') }}">{{ $invoice->exists ? $invoice->title() : 'İnvoyslar' }}</a></p><h1>{{ $invoice->exists ? 'İnvoysun məlumatları' : 'Yeni invoys' }}</h1>
@if ($suppliers->isEmpty())<p class="note warning">Təchizatçı siyahısı boşdur. Satınalma mütəxəssisindən təchizatçını əlavə etməyi xahiş edin.</p>@endif
<form method="post" enctype="multipart/form-data" action="{{ $invoice->exists ? route('invoices.edit', $invoice->id) : route('invoices.create') }}">@csrf @if ($invoice->exists) @method('put') @else @include('partials.once') @endif
@include('partials.input', ['name' => 'supplier_id', 'label' => 'Təchizatçı', 'value' => $invoice->supplier_id, 'options' => ['' => 'Seçin'] + $suppliers->all()])
@include('partials.input', ['name' => 'number', 'label' => 'İnvoysun nömrəsi', 'value' => $invoice->number, 'extra' => ['maxlength' => 60, 'autocomplete' => 'off']])
@include('partials.input', ['name' => 'dated_on', 'label' => 'İnvoysun tarixi', 'type' => 'date', 'value' => $invoice->dated_on?->format('Y-m-d'), 'extra' => ['max' => today()->format('Y-m-d')]])
@include('partials.input', ['name' => 'due_on', 'label' => 'Son ödəniş tarixi', 'type' => 'date', 'optional' => true, 'value' => $invoice->due_on?->format('Y-m-d'), 'hint' => 'Boş qalsa, təchizatçının ödəniş müddəti ilə hesablanır.'])
@include('partials.input', ['name' => 'total', 'label' => 'İnvoysun yekun məbləği, AZN', 'value' => $sum($invoice->total), 'hint' => 'Ödəniləcək məbləğ: endirim çıxılıb, çatdırılma daxildir.', 'extra' => ['inputmode' => 'decimal', 'autocomplete' => 'off']])
@include('partials.input', ['name' => 'discount', 'label' => 'O cümlədən endirim, AZN', 'optional' => true, 'value' => $sum($invoice->discount), 'extra' => ['inputmode' => 'decimal', 'autocomplete' => 'off']])
@include('partials.input', ['name' => 'delivery', 'label' => 'O cümlədən çatdırılma, AZN', 'optional' => true, 'value' => $sum($invoice->delivery), 'extra' => ['inputmode' => 'decimal', 'autocomplete' => 'off']])
@include('partials.input', ['name' => 'file', 'label' => $invoice->exists ? 'Daha bir fayl' : 'İnvoysun fotosu və ya faylı', 'type' => 'file', 'optional' => $invoice->exists, 'hint' => 'JPG, PNG və ya PDF, 10 MB-a qədər.', 'extra' => ['accept' => 'image/jpeg,image/png,application/pdf']])
<button class="btn wide">{{ $invoice->exists ? 'Yadda saxla' : 'Davam et' }}</button></form></div>
@endsection
