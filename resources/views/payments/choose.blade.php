@extends('layout')
@section('title', 'Ödəniş yaz')
@section('content')
<p class="crumb"><a href="{{ route('payments') }}">Ödənişlər</a></p>
<div class="head"><h1>Kimə ödənilib?</h1>@if ($lists->isNotEmpty())<a class="btn quiet" href="{{ $lists->count() === 1 ? route('payments.list', $lists->first()->id) : route('payments.create', ['siyahi' => 1]) }}">Siyahı ilə ödə</a>@endif</div>
<form class="filter one" method="get" role="search"><input name="q" value="{{ $query }}" placeholder="Ad, telefon və ya VÖEN" aria-label="Axtarış"><button class="btn">Axtar</button>@if ($query !== '')<a class="btn quiet" href="{{ route('payments.create') }}">Təmizlə</a>@endif</form>
<div>@forelse ($rows as $row)<a class="row" href="{{ $row->url }}"><strong>{{ $row->name }}</strong><span class="hint">{{ $row->about }}</span>@if ($row->debt->isPositive())<b>Borc: {{ azn($row->debt) }} AZN</b>@endif</a>
@empty @if ($rows->onFirstPage())<p class="empty">@if ($query === '')@include('suppliers.none') Usta, podratçı və texnika sahibi layihədə yazılandan sonra burada görünür.@else Heç kim tapılmadı. Adı başqa cür yazıb yoxlayın. Usta, podratçı və texnika sahibi layihədə yazılandan sonra burada görünür.@endif</p>@endif @endforelse</div>
@include('partials.pages', ['list' => $rows, 'back' => 'Əvvəlki səhifə', 'next' => 'Növbəti səhifə'])
<p class="hint" style="margin-top:14px">Nəqliyyat, rabitə və birdəfəlik iş üçün ödənişi <a href="{{ route('expenses') }}">əlavə xərclərdə</a> yazın.</p>
@endsection
