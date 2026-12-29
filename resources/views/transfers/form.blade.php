@extends('layout')
@section('title', $title = $site->id === $item->site_id ? 'Başqa mövqeyə keçir' : 'Başqa binaya ver')
@section('content')
<div class="narrow"><p class="crumb"><a href="{{ $back }}">Başqa mövqe seç</a></p><h1>{{ $title }}</h1>
<dl class="facts">@include('transfers.ends') @include('transfers.here')</dl>
<form method="post" action="{{ $url }}">@csrf @include('partials.once')<input type="hidden" name="hara" value="{{ $site->code }}">
@if ($target->exists)<input type="hidden" name="movqe" value="{{ $target->ref() }}">
@else<input type="hidden" name="esas" value="{{ $parent?->ref() ?? 'yox' }}">
@include('partials.input', ['name' => 'name', 'label' => 'Materialın adı', 'value' => $target->name, 'hint' => $parent ? "Əsas material: {$parent->code()} {$parent->name}" : 'Ayrıca material, əlavə detal deyil.', 'extra' => ['maxlength' => 300]])@endif
@if (count($owners) > 1)@include('partials.input', ['name' => 'owner', 'label' => 'Kimin materialı?', 'options' => ['company' => 'Şirkətin', 'customer' => 'Sifarişçinin']])
@else<input type="hidden" name="owner" value="{{ array_key_first($owners) }}">@endif
@include('partials.input', ['name' => 'quantity', 'label' => "Nə qədər verilir, {$item->unit}?", 'extra' => ['inputmode' => 'decimal', 'autocomplete' => 'off']])
@include('partials.input', ['name' => 'reason', 'label' => 'Səbəb', 'extra' => ['maxlength' => 300, 'placeholder' => 'Məsələn: orada iş dayanıb, burada isə artıqdır']])
@include('partials.input', ['name' => 'happened_on', 'label' => 'Tarix', 'type' => 'date', 'value' => today()->format('Y-m-d'), 'extra' => ['max' => today()->format('Y-m-d')]])
@if ($products)@include('transfers.products')@endif
@if (auth()->user()->decidesTransfers())<button class="btn wide">Materialı köçür</button>
@else<p class="hint">Layihə rəhbəri təsdiq edəndən sonra material köçürüləcək.</p><button class="btn wide">Təsdiqə göndər</button>@endif</form></div>
@endsection
