@extends('layout')
@section('title', 'Təchizatçılar')
@section('content')
@include('partials.tabs')
<div class="head"><h1>Təchizatçılar</h1>@can('edit-purchases')<a class="btn" href="{{ route('suppliers.create') }}">Yeni təchizatçı</a>@endcan</div>
<form class="filter one" method="get" role="search"><input name="q" value="{{ $query }}" placeholder="Ad, VÖEN və ya məhsul" aria-label="Axtarış"><button class="btn @can('edit-purchases') quiet @endcan">Axtar</button>@if ($query !== '')<a class="btn quiet" href="{{ route('suppliers') }}">Təmizlə</a>@endif</form>
<div>@forelse ($suppliers as $supplier)<a class="row" href="{{ route('suppliers.show', $supplier->id) }}"><strong>{{ $supplier->name }}</strong><span class="hint">{{ $supplier->categories }}</span><b>{{ $supplier->phone }}</b></a>
@empty @if ($suppliers->onFirstPage())<p class="empty">@if ($query !== '')Uyğun təchizatçı tapılmadı.@else Hələ təchizatçı yoxdur. @can('edit-purchases')Sifariş vermək üçün əvvəlcə təchizatçı əlavə edin.@endcan @endif</p>@endif @endforelse</div>
@include('partials.pages', ['list' => $suppliers, 'back' => 'Əvvəlki səhifə', 'next' => 'Növbəti səhifə'])
@endsection
