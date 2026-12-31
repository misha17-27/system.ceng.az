@extends('layout')
@section('title', $title)
@section('content')
<div class="narrow"><p class="crumb"><a href="{{ $url }}">Başqa material seç</a></p>
@if ($item)
<h1>{{ $item->name }}</h1><p class="hint"><span class="code">{{ $item->code() }}</span> {{ $item->chosenHint() }}</p>
@else
<h1>Smetada olmayan material</h1>
<p>{{ $parent ? "Əsas material: {$parent->code()} {$parent->name}" : 'Ayrıca material, əlavə detal deyil.' }}</p>
@endif
<form method="post" action="{{ $url }}" enctype="multipart/form-data">@csrf @include('partials.once')
@foreach ($keep as $kept => $said)<input type="hidden" name="{{ $kept }}" value="{{ $said }}">@endforeach

@if ($item)<input type="hidden" name="movqe" value="{{ $item->ref() }}">
@else
<input type="hidden" name="esas" value="{{ $parent?->ref() ?? 'yox' }}">
@include('partials.input', ['name' => 'name', 'label' => 'Materialın adı', 'value' => $preset['name'] ?? '', 'extra' => ['maxlength' => 300]])
@include('partials.input', ['name' => 'unit', 'label' => 'Ölçü vahidi', 'value' => $preset['unit'] ?? '', 'hint' => 'Məsələn: ədəd, m, m², kq', 'extra' => ['maxlength' => 20]])
@include('partials.input', ['name' => 'site_id', 'label' => 'Bina', 'value' => $preset['site_id'] ?? $parent?->site_id, 'options' => ['' => 'Seçin'] + $sites->mapWithKeys(fn ($site) => [$site->id => "{$site->code} {$site->name}"])->all()])
@include('partials.input', ['name' => 'extra_reason', 'label' => 'Niyə lazımdır?', 'value' => $preset['extra_reason'] ?? '', 'extra' => ['maxlength' => 300]])
@endif
@include($fields)
<button class="btn wide">{{ $button ?? 'Əlavə et' }}</button></form></div>
@endsection
