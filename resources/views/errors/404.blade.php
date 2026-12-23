@extends('layout')
@section('title', 'Səhifə tapılmadı')
@section('content')
<div class="empty"><h1>Səhifə tapılmadı</h1><p>Ünvan yanlışdır və ya bu məlumat sizə açıq deyil.</p><a class="btn" href="{{ url('/') }}">Layihələrə qayıt</a></div>
@endsection
