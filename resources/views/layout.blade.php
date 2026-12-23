<!doctype html>
<html lang="az">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>@yield('title', 'Tikinti layihələri')</title>
<link rel="icon" type="image/png" href="{{ asset('img/icon.png') }}">
@foreach (['Regular', 'SemiBold', 'Bold'] as $font)<link rel="preload" href="{{ asset("fonts/montserrat-{$font}.woff") }}" as="font" type="font/woff" crossorigin>
@endforeach
<link rel="stylesheet" href="{{ asset('css/app.css') }}?v={{ filemtime(public_path('css/app.css')) }}">
</head>
<body @guest class="guest" @endguest>
@auth
@php($menu = App\Support\Menu::of(auth()->user()))
<header class="bar"><div>
  <a class="brand" href="{{ route('home') }}"><img src="{{ asset('img/logo.png') }}" alt="Caspian Engineering Group" width="146" height="54"></a>
  <nav aria-label="Bölmələr">@include('partials.nav')</nav>
  @can('see-tasks')@include('partials.bell')@endcan
  <div class="me">
    <a href="{{ route('password') }}" title="Parolu dəyiş">{{ auth()->user()->full_name }}</a>
    <form method="post" action="{{ route('logout') }}">@csrf<button class="link">Çıxış</button></form>
  </div>
  <details class="menu"><summary>Menyu</summary><nav aria-label="Menyu">@include('partials.nav')
    <a href="{{ route('password') }}">Parolu dəyiş ({{ auth()->user()->full_name }})</a>
    <form method="post" action="{{ route('logout') }}">@csrf<button class="link">Çıxış</button></form></nav></details>
  @can('search')@include('partials.find')@endcan
</div></header>
@endauth
<main>
  @foreach (['success', 'warning'] as $kind)
    @if (session($kind))<p class="note {{ $kind }}" role="status">{{ session($kind) }}</p>@endif
  @endforeach
  @error('project')<p class="note error" role="alert">{{ $message }}</p>@enderror
  @yield('content')
</main>
</body>
</html>
