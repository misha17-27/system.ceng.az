@extends('layout')
@section('title', 'Fayl çox böyükdür')
@section('content')
<div class="empty"><h1>Fayl çox böyükdür</h1><p>Geri qayıdın. Hər fayl 10 MB-dan kiçik olmalıdır. Fotolar çoxdursa, onları hissə-hissə, 5-5 yükləyin.</p><a class="btn" href="{{ url('/') }}">Layihələrə qayıt</a></div>
@endsection
