@extends('layout')
@section('title', 'Yeni qəbul')
@section('content')
<div class="narrow"><p class="crumb"><a href="{{ route('receipts.create', $project->id) }}">Geri</a></p><h1>Yeni qəbul</h1>
<p>{{ $order ? "Sifariş № {$order->number}, {$order->supplier->name}" : App\Models\Receipt::SOURCES[$source].($source === 'customer' ? '. Bu material qalığa düşür, amma xərc və borc yaratmır.' : '.') }}</p>
<form method="post" enctype="multipart/form-data" action="{{ route('receipts.create', $project->id) }}">@csrf @include('partials.once')
<input type="hidden" name="source" value="{{ $source }}">@if ($order)<input type="hidden" name="order_id" value="{{ $order->id }}">@endif
@if (! $order && $source === 'company')
@if ($suppliers->isEmpty())<p class="note warning">Təchizatçı siyahısı boşdur. Satınalma mütəxəssisindən təchizatçını əlavə etməyi xahiş edin.</p>@endif
@include('partials.input', ['name' => 'supplier_id', 'label' => 'Təchizatçı', 'options' => ['' => 'Seçin'] + $suppliers->all()])@endif
@include('partials.input', ['name' => 'received_on', 'label' => 'Nə vaxt gəlib?', 'type' => 'date', 'value' => today()->format('Y-m-d'), 'extra' => ['max' => today()->format('Y-m-d')]])
@include('partials.input', ['name' => 'waybill_number', 'label' => 'Qaimənin nömrəsi', 'optional' => true, 'extra' => ['maxlength' => 60]])
@include('partials.input', ['name' => 'photo', 'label' => 'Qaimənin fotosu', 'type' => 'file', 'optional' => true, 'hint' => 'JPG, PNG və ya PDF. Sonra da əlavə etmək olar.', 'extra' => ['accept' => 'image/jpeg,image/png,application/pdf']])
<button class="btn wide">Davam et</button></form></div>
@endsection
