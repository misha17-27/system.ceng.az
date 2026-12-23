@extends('layout')
@section('title', 'Ödənişlər')
@section('content')
@include('partials.tabs')
<div class="head"><h1>Ödənişlər</h1>@can('edit-money')<a class="btn" href="{{ route('payments.create') }}">Təchizatçıya ödəniş yaz</a>@endcan</div>
<div>@include('payments.rows', ['empty' => 'Hələ ödəniş yazılmayıb.'])</div>
@include('partials.pages', ['list' => $payments])
@endsection
