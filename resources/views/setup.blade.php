@extends('layout')
@section('title', 'İlk quraşdırma')
@section('content')
<div class="door"><span class="brand"><img src="{{ versioned('img/logo.png') }}" alt="Caspian Engineering Group" width="414" height="153"></span><h1>İlk quraşdırma</h1><p>Şirkət rəhbərinin hesabını yaradın.</p>
<form method="post">@csrf
@include('partials.input', ['name' => 'full_name', 'label' => 'Ad və soyad'])
@include('partials.input', ['name' => 'username', 'label' => 'İstifadəçi adı', 'hint' => 'Latın hərfləri ilə. Məsələn: rehber', 'extra' => ['autocapitalize' => 'none', 'autocomplete' => 'username']])
@include('partials.input', ['name' => 'password', 'label' => 'Parol', 'type' => 'password', 'hint' => 'Ən azı 8 simvol, hərf və rəqəm.', 'extra' => ['autocomplete' => 'new-password']])
<button class="btn wide">Hesabı yarat</button></form></div>
@endsection
