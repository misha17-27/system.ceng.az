@extends('layout')
@section('title', 'Texnika gəldi')
@section('content')
@php($here = fn (array $more = []) => route('deals.machine', [$project->id, ...$kept, ...$more]))
<div class="narrow"><p class="crumb"><a href="{{ $report ? route('reports.machines', $report->id) : route('deals', $project->id) }}">{{ $report ? $report->title() : 'Ustalar və texnika' }}</a></p>
<h1>Texnika gəldi</h1>
@if ($machine)<dl class="facts"><div><dt>Nə gəlib?</dt><dd>{{ $machine->title() }}<br><a href="{{ $here() }}">Başqasını seç</a></dd></div>@if ($machine->is_own)<div><dt>Kimindir?</dt><dd>Bizimdir</dd></div>@endif</dl>
@else
@if ($known->isNotEmpty() || ! $known->onFirstPage() || $query !== '')<section><h2>Siyahıda varsa, üzərinə basın</h2>
@if ($known->hasPages() || $query !== '')<form class="filter one" method="get" role="search">@foreach ($kept as $key => $word)<input type="hidden" name="{{ $key }}" value="{{ $word }}">@endforeach<input name="q" value="{{ $query }}" placeholder="Növü, nömrəsi və ya sahibi" aria-label="Texnika axtar"><button class="btn quiet">Axtar</button>@if ($query !== '')<a class="btn quiet" href="{{ $here() }}">Təmizlə</a>@endif</form>@endif
@forelse ($known as $one)<a class="row" href="{{ $here(['texnika' => $one->id]) }}"><strong>{{ $one->title() }}</strong><span class="hint">{{ $whose[$one->id] }}</span></a>
@empty<p class="empty">Tapılmadı. Başqa söz yazın və ya aşağıda yeni texnikanı yazın.</p>@endforelse
@include('partials.pages', ['list' => $known, 'back' => 'Əvvəlki səhifə', 'next' => 'Növbəti səhifə'])</section>
<h2 style="margin-top:26px">Siyahıda yoxdursa, yazın</h2>@endif
@endif
<form method="post" action="{{ $here($machine ? ['texnika' => $machine->id] : []) }}">@csrf @include('partials.once')
@unless ($machine)@include('partials.input', ['name' => 'kind', 'label' => 'Nə gəlib?', 'extra' => ['maxlength' => 150, 'placeholder' => 'Məsələn: Ekskavator']])
@include('partials.input', ['name' => 'number', 'label' => 'Nömrəsi', 'optional' => true, 'extra' => ['maxlength' => 60, 'autocomplete' => 'off'], 'hint' => 'Dövlət nömrəsi və ya bizim verdiyimiz nömrə.'])@endunless
@unless ($machine?->is_own)@include('machines.whose', ['chosen' => $owner, 'isOurs' => $machine === null])@endunless
@include('partials.input', ['name' => 'site_id', 'label' => 'Hansı binada işləyəcək?', 'value' => $deal->site_id, 'options' => ['' => $deal::EVERYWHERE] + $sites->mapWithKeys(fn ($site) => [$site->id => "{$site->code} {$site->name}"])->all()])
@include('partials.input', ['name' => 'came_on', 'label' => 'Hansı gün gəlib?', 'type' => 'date', 'value' => $day, 'extra' => ['max' => today()->format('Y-m-d')]])
@include('partials.input', ['name' => 'came_at', 'label' => 'Saat neçədə?', 'type' => 'time', 'value' => $time])
<details class="more" style="margin:0 0 18px" @if ($errors->hasAny(['operator', 'responsible_id', 'ticked', 'ticked.*'])) open @endif><summary class="btn quiet">{{ $machine?->is_own ? 'Operator, cavabdeh' : 'Operator, cavabdeh, qiymətə nə daxildir' }}</summary>
@include('machines.more', ['hasPrice' => ! $machine?->is_own])</details>
@include('machines.elsewhere')
<button class="btn wide">Gəldiyini yaz</button></form>
@unless ($machine?->is_own)<p class="hint">Qiyməti burada yazmaq lazım deyil: onu sonra maliyyə əməkdaşı və ya şirkət rəhbəri yazır.</p>@endunless</div>
@endsection
