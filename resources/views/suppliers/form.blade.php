@extends('layout')
@section('title', 'Təchizatçı')
@section('content')
<div class="narrow"><p class="crumb"><a href="{{ route('suppliers') }}">Təchizatçılar</a></p><h1>{{ $supplier->name ?? 'Yeni təchizatçı' }}</h1>
<form method="post" action="{{ $supplier->exists ? route('suppliers.update', $supplier->id) : route('suppliers.store') }}">@csrf @if ($supplier->exists) @method('put')<input type="hidden" name="version" value="{{ App\Http\Controllers\Controller::version($supplier) }}">@else @include('partials.once') @endif
@include('partials.input', ['name' => 'name', 'label' => 'Ad', 'value' => $supplier->name])
@include('partials.input', ['name' => 'categories', 'label' => 'Nə satır?', 'value' => $supplier->categories, 'optional' => true, 'hint' => 'Məsələn: sement, armatur, boya'])
@include('partials.input', ['name' => 'contact', 'label' => 'Əlaqə şəxsi', 'value' => $supplier->contact, 'optional' => true])
@include('partials.input', ['name' => 'phone', 'label' => 'Telefon', 'type' => 'tel', 'value' => $supplier->phone, 'optional' => true])
@include('partials.input', ['name' => 'email', 'label' => 'E-poçt', 'type' => 'email', 'value' => $supplier->email, 'optional' => true])
@include('partials.input', ['name' => 'address', 'label' => 'Ünvan', 'value' => $supplier->address, 'optional' => true])
@include('partials.input', ['name' => 'voen', 'label' => 'VÖEN', 'value' => $supplier->voen, 'optional' => true])
@include('partials.input', ['name' => 'payment_days', 'label' => 'Ödəniş müddəti, gün', 'value' => $supplier->payment_days, 'optional' => true, 'hint' => 'Məsələn: 30', 'extra' => ['inputmode' => 'numeric']])
@include('partials.input', ['name' => 'note', 'label' => 'Qeyd', 'value' => $supplier->note, 'optional' => true])
<div class="actions"><button class="btn">Yadda saxla</button><a class="btn quiet" href="{{ $supplier->exists ? route('suppliers.show', $supplier->id) : route('suppliers') }}">Geri</a></div></form></div>
@endsection
