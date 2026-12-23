@extends('layout')
@section('title', 'Fayl çox böyükdür')
@section('content')
<div class="empty"><h1>Fayl çox böyükdür</h1><p>Geri qayıdın və 10 MB-dan kiçik fayl seçin.</p><a class="btn" href="{{ url('/') }}">Layihələrə qayıt</a></div>
@endsection
