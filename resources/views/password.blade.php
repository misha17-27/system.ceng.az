@extends('layout')
@section('title', 'Parolu dəyiş')
@section('content')
<div class="narrow"><h1>Parolu dəyiş</h1>
@if (auth()->user()->must_change_password)<p>Sizə verilən parolu öz parolunuzla əvəz edin.</p>@endif
<form method="post">@csrf
@include('partials.input', ['name' => 'current_password', 'label' => 'Hazırkı parol', 'type' => 'password', 'extra' => ['autocomplete' => 'current-password']])
@include('partials.input', ['name' => 'password', 'label' => 'Yeni parol', 'type' => 'password', 'hint' => 'Ən azı 8 simvol, hərf və rəqəm.', 'extra' => ['autocomplete' => 'new-password']])
@include('partials.input', ['name' => 'password_confirmation', 'label' => 'Yeni parol təkrar', 'type' => 'password', 'extra' => ['autocomplete' => 'new-password']])
<button class="btn">Yadda saxla</button></form></div>
@endsection
