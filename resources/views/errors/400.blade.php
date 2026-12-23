@extends('layout')
@section('title', 'Məlumat oxunmadı')
@section('content')
<div class="empty"><h1>Məlumat oxunmadı</h1><p>Səhifəni yenidən açın və məlumatı təkrar yazın.</p><a class="btn" href="{{ url('/') }}">Layihələrə qayıt</a></div>
@endsection
