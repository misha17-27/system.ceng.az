@extends('layout')
@section('title', 'Müvəqqəti parol')
@section('content')
<div class="narrow"><h1>{{ $person->full_name }} üçün {{ $person->is_active ? 'giriş hazırdır' : 'yeni parol' }}</h1>
@unless ($person->is_active)<p class="note error">Bu hesab deaktivdir. Əməkdaş daxil ola bilsin deyə, onun səhifəsində “Hesab aktivdir” seçin və yadda saxlayın.</p>@endunless
<dl class="sums"><div><dt>İstifadəçi adı</dt><dd>{{ $person->username }}</dd></div><div><dt>Müvəqqəti parol</dt><dd class="secret">{{ $code }}</dd></div></dl>
<p class="note warning">Bu parol yalnız bir dəfə göstərilir. Onu əməkdaşa indi verin. İlk girişdə sistem parolu dəyişməyi tələb edəcək.</p>
<a class="btn" href="{{ route('users') }}">Hazırdır</a></div>
@endsection
