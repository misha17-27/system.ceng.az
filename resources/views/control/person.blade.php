@extends('layout')
@section('title', $isOwn ? 'Mənim balım' : $person->full_name)
@section('content')
@php($day = fn (string $date) => Illuminate\Support\Carbon::parse($date)->format('d.m.Y'))
@if ($isOwn)<p class="crumb"><a href="{{ route('tasks') }}">Tapşırıqlar</a></p><h1>Mənim balım</h1>
@else<p class="crumb"><a href="{{ route('control', $period) }}#emekdaslar">Nəzarət</a></p><h1>{{ $person->full_name }}</h1><p class="hint">{{ collect([$person->roleNames(), $person->phone])->filter()->implode(', ') }}</p>@endif
<form class="filter dates" method="get">
@include('partials.input', ['name' => 'bas', 'label' => 'Hansı tarixdən', 'type' => 'date', 'value' => $period['bas']])
@include('partials.input', ['name' => 'son', 'label' => 'Hansı tarixə qədər', 'type' => 'date', 'value' => $period['son']])
<button class="btn">Göstər</button></form>
@if ($score)@php([$points, $numbers] = [$score->points(), $score->numbers()])
@if ($points === null)<p class="note">Məlumat azdır: bal üçün ən azı {{ $score::LEAST }} hesabat və ya iş lazımdır, indi {{ count($score->marks) }} var.</p>@endif
<dl class="sums">@if ($points !== null)<div><dt>Bal</dt><dd>{{ $points }}</dd></div>@endif
<div><dt>Hesabat verib</dt><dd>{{ $score->reported() }}</dd></div><div><dt>Vaxtında görülən iş</dt><dd>{{ $numbers['inTime'] }}</dd></div>
<div><dt>Gecikən iş</dt><dd>{{ $numbers['late'] }}</dd></div><div><dt>Geri qaytarılan hesabat</dt><dd>{{ $numbers['returned'] }}</dd></div></dl>
<p class="hint">Vaxtında görülən iş tam, gecikən və ya geri qaytarılan yarım, görülməyən sıfır sayılır. Bal 100-dən hesablanır.</p>
@foreach (['azaldan' => ['Balı azaldanlar', 'Balı azaldan iş yoxdur.', $lowered], 'vaxtinda' => ['Vaxtında görülənlər', 'Bu dövrdə yoxdur.', $inTime]] as $part => [$heading, $nothing, $found])<section id="{{ $part }}"><h2>{{ $heading }}</h2>
@foreach ($found->marks as $mark)@php($url = $mark->url(auth()->user()))@if ($url)<a class="row" href="{{ $url }}">@else<div class="row">@endif
<strong>{{ $mark->title }}</strong><span class="hint">{{ $mark->kind === 'report' ? '' : 'son tarix: ' }}{{ collect([$day($mark->day), $projects->get($mark->projectId)?->title()])->filter()->implode(', ') }}</span>@if ($mark->why)<span class="tag {{ $mark->halves ? 'preparing' : 'loss' }}">{{ $mark->why }}</span>@endif
@if ($url)</a>@else</div>@endif
@endforeach
@if ($found->elsewhere && ! $found->marks->hasMorePages())<div class="row"><strong>Başqa layihələr: {{ $found->elsewhere }}</strong><span class="hint">Bu layihələr sizə açıq deyil, ona görə yalnız hesabat və işlərin sayı göstərilir.</span></div>
@elseif (! $found->elsewhere && $found->marks->isEmpty())<p class="empty">{{ $nothing }}</p>@endif
@include('partials.pages', ['list' => $found->marks])</section>
@endforeach @endif
@endsection
