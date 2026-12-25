@extends('layout')
@section('title', 'Giriş')
@section('content')
<div class="door"><span class="brand"><img src="{{ versioned('img/logo.png') }}" alt="Caspian Engineering Group" width="414" height="153"></span><h1>Tikinti layihələri</h1>
<form method="post">@csrf
  @if ($errors->any())<p class="note error" role="alert">{{ $errors->first() }}</p>@endif
  <div class="field"><label for="u">İstifadəçi adı</label><input id="u" name="username" value="{{ old('username') }}" autocomplete="username" autocapitalize="none" required autofocus></div>
  <div class="field"><label for="p">Parol</label><input id="p" type="password" name="password" autocomplete="current-password" required></div>
  <button class="btn wide">Daxil ol</button>
</form>
<p class="hint">Parolu unutmusunuzsa, administratora müraciət edin.</p></div>
@endsection
