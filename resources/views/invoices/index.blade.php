@extends('layout')
@section('title', 'İnvoyslar')
@section('content')
@include('partials.tabs')
<div class="head"><h1>İnvoyslar</h1>@can('edit-money')<a class="btn" href="{{ route('invoices.create') }}">Yeni invoys</a>@endcan</div>
<form class="filter" method="get" role="search">
  <input name="q" value="{{ $query }}" placeholder="Təchizatçı, nömrə, layihə və ya tarix" aria-label="Axtarış">
  <select name="hal" aria-label="Vəziyyət">@foreach (App\Http\Controllers\InvoiceController::FILTERS as $key => $name)<option value="{{ $key }}" @selected($key === $chosen)>{{ $name }}</option>@endforeach</select>
  <button class="btn @can('edit-money') quiet @endcan">Axtar</button>@if ($query !== '' || $chosen !== '')<a class="btn quiet" href="{{ route('invoices') }}">Təmizlə</a>@endif
</form>
<div>@include('invoices.rows', ['empty' => $query !== '' || $chosen !== '' ? 'Uyğun invoys tapılmadı.' : 'Hələ invoys yoxdur.'.(auth()->user()->editsMoney() ? ' Təchizatçıdan invoys gələndə “Yeni invoys” düyməsini basın.' : '')])</div>
@include('partials.pages', ['list' => $invoices])
@endsection
