@extends('layout')
@section('title', $title)
@section('content')
<div class="narrow"><p class="crumb"><a href="{{ $url }}">{{ $other }}</a></p>
<h1>{{ $item->name }}</h1><p class="hint"><span class="code">{{ $item->code() }}</span> {{ $item->chosenHint() }}</p>
<dl class="sums small">@foreach ($figures as $name => $figure)<div><dt>{{ $name }}</dt><dd>{{ qty($figure) }} {{ $item->unit }}</dd></div>@endforeach</dl>
@if ($next ?? null)<p class="note warning">Bu mövqenin həcmi bitib, davamı <a class="code" href="{{ route('reports.work', [$report->id, 'movqe' => $next->ref()]) }}">{{ $next->code() }}</a>. Görülən işi oraya yazın.</p>@endif
@if (isset($direct) && $direct->isNotEmpty())<p class="note">@foreach ($direct as $use){{ $use->text() }}<br>@endforeach Qəbulda yazılıb, hesabata ikinci dəfə yazmayın.</p>@endif
<form method="post" action="{{ $url }}">@csrf<input type="hidden" name="movqe" value="{{ $item->ref() }}">
@if ($owners)@include('partials.input', ['name' => 'owner', 'label' => 'Kimin materialı?', 'value' => $owner, 'options' => $owners])
@elseif (isset($owner))<input type="hidden" name="owner" value="{{ $owner }}">@endif
@include('partials.input', ['name' => 'quantity', 'label' => "{$label}, {$item->unit}", 'value' => $quantity === null ? '' : str_replace("\u{00A0}", '', qty($quantity)), 'hint' => 'Yalnız '.$report->work_date->format('d.m.Y').' tarixi üçün.', 'extra' => ['inputmode' => 'decimal', 'autocomplete' => 'off']])
@includeWhen(isset($questions), 'reports.doers')
<button class="btn wide">Yaz</button></form></div>
@endsection
