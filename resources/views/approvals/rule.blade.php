@extends('layout')
@section('title', $item->name)
@section('content')
@php($work = $item instanceof App\Models\EstimateLine && $item->kind === 'work')
<div class="narrow"><p class="crumb"><a href="{{ route('approvals.rule', $project->id) }}">Başqa mövqe seç</a></p>
<h1>{{ $item->name }}</h1><p class="hint"><span class="code">{{ $item->code() }}</span> {{ $item->chosenHint() }}</p>
<p>{{ $work ? 'Bu iş üçün alınan bütün materialları əvvəlcə sifarişçi təsdiq edəcək: işə aid əlavə detalları və iş qrafikində bu işə yazılan materialları.' : 'Bu materialı almazdan əvvəl sifarişçi təsdiq edəcək.' }}</p>
<form method="post" action="{{ route('approvals.rule', $project->id) }}">@csrf<input type="hidden" name="movqe" value="{{ $item->ref() }}"><button class="btn wide">Siyahıya əlavə et</button></form></div>
@endsection
