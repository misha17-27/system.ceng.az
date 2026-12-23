@extends('layout')
@section('title', 'Sifarişçi')
@section('content')
<div class="narrow"><p class="crumb"><a href="{{ route('customers') }}">Sifarişçilər</a></p><h1>{{ $customer->name ?? 'Yeni sifarişçi' }}</h1>
<form method="post" action="{{ $customer->exists ? route('customers.update', $customer) : route('customers.store') }}">@csrf @if ($customer->exists) @method('put') @endif
@include('partials.input', ['name' => 'name', 'label' => 'Ad', 'value' => $customer->name])
@include('partials.input', ['name' => 'sector', 'label' => 'Sektor', 'value' => $customer->sector, 'options' => $customer::SECTORS])
@include('partials.input', ['name' => 'voen', 'label' => 'VÖEN', 'value' => $customer->voen, 'optional' => true])
@include('partials.input', ['name' => 'contact', 'label' => 'Əlaqə şəxsi', 'value' => $customer->contact, 'optional' => true])
@include('partials.input', ['name' => 'phone', 'label' => 'Telefon', 'type' => 'tel', 'value' => $customer->phone, 'optional' => true])
@include('partials.input', ['name' => 'email', 'label' => 'E-poçt', 'type' => 'email', 'value' => $customer->email, 'optional' => true])
@include('partials.input', ['name' => 'address', 'label' => 'Ünvan', 'value' => $customer->address, 'optional' => true])
<button class="btn">Yadda saxla</button></form></div>
@endsection
