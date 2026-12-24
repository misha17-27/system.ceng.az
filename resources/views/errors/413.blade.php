@extends('layout')
@section('title', 'Fayl çox böyükdür')
@section('content')
<div class="empty"><h1>Fayl çox böyükdür</h1><p>Geri qayıdın. Foto və sənəd 10 MB-dan, cizgi 50 MB-dan kiçik olmalıdır. Fayllar çoxdursa, onları hissə-hissə yükləyin.</p><a class="btn" href="{{ url('/') }}">Layihələrə qayıt</a></div>
@endsection
