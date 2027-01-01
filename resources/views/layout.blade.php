<!doctype html>
<html lang="az">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>@yield('title', 'Tikinti layihələri')</title>
<link rel="icon" type="image/png" href="{{ versioned('img/icon.png') }}">
@foreach (['Regular', 'SemiBold', 'Bold'] as $font)<link rel="preload" href="{{ asset("fonts/montserrat-{$font}.woff") }}" as="font" type="font/woff" crossorigin>
@endforeach
<link rel="stylesheet" href="{{ versioned('css/app.css') }}">
</head>
<body @guest class="guest" @endguest>
@auth
@php($menu = App\Support\Menu::of(auth()->user()))
<header class="bar"><div>
  <a class="brand" href="{{ route('home') }}"><img src="{{ versioned('img/logo.png') }}" alt="Caspian Engineering Group" width="146" height="54"></a>
  <nav aria-label="Bölmələr">@include('partials.nav')</nav>
  @can('see-notices')@include('partials.bell')@endcan
  <div class="me">
    <a href="{{ route('guide') }}" @if (request()->routeIs('guide')) aria-current="page" @endif>Təlimat</a>
    <a href="{{ route('password') }}" title="Parolu dəyiş">{{ auth()->user()->full_name }}</a>
    <form method="post" action="{{ route('logout') }}">@csrf<button class="link">Çıxış</button></form>
  </div>
  <details class="menu"><summary>Menyu</summary><nav aria-label="Menyu">@include('partials.nav')
    @can('use-assistant')<a href="{{ route('assistant') }}" @if (request()->routeIs('assistant*')) aria-current="page" @endif>Səsli köməkçi</a>@endcan

    <a href="{{ route('guide') }}" @if (request()->routeIs('guide')) aria-current="page" @endif>Təlimat</a>
    <a href="{{ route('password') }}">Parolu dəyiş ({{ auth()->user()->full_name }})</a>
    <form method="post" action="{{ route('logout') }}">@csrf<button class="link">Çıxış</button></form></nav></details>
  @can('search')@include('partials.find')@endcan

  @can('use-assistant')<a class="ask" href="{{ route('assistant') }}" @if (request()->routeIs('assistant*')) aria-current="page" @endif>Səsli köməkçi</a>@endcan
</div></header>
@endauth
<main>
  @include('partials.said', ['at' => null])
  @error('project')<p class="note error" role="alert">{{ $message }}</p>@enderror
  @yield('content')
</main>
</body>
</html>
