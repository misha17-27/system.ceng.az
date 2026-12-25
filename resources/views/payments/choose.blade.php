@extends('layout')
@section('title', 'Təchizatçıya ödəniş')
@section('content')
<p class="crumb"><a href="{{ route('payments') }}">Ödənişlər</a></p><h1>Kimə ödənilib?</h1>
<form class="filter one" method="get" role="search"><input name="q" value="{{ $query }}" placeholder="Ad və ya VÖEN" aria-label="Axtarış"><button class="btn">Axtar</button></form>
<div>@forelse ($suppliers as $supplier)<a class="row" href="{{ route('payments.create', ['techizatci' => $supplier->id]) }}"><strong>{{ $supplier->name }}</strong><span class="hint">{{ $supplier->categories }}</span>@if ($supplier->debt->isPositive())<b>Borc: {{ azn($supplier->debt) }} AZN</b>@endif</a>
@empty @if ($suppliers->onFirstPage())<p class="empty">{{ $query === '' ? 'Təchizatçı siyahısı boşdur. Satınalma mütəxəssisindən təchizatçını əlavə etməyi xahiş edin.' : 'Uyğun təchizatçı tapılmadı.' }}</p>@endif @endforelse</div>
@include('partials.pages', ['list' => $suppliers, 'back' => 'Əvvəlki səhifə', 'next' => 'Növbəti səhifə'])
<p class="hint" style="margin-top:14px">Usta, nəqliyyat və icarə üçün ödənişi <a href="{{ route('expenses') }}">əlavə xərclərdə</a> yazın.</p>
@endsection
