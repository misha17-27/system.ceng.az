@extends('layout')
@section('title', $project->isTender() ? 'Əraziyə baxış' : 'Hazırlıq işləri')
@section('content')
@php($visit = $notes ? route('visits.create', $project->id) : null)
<p class="crumb"><a href="{{ $project->url() }}">{{ $project->title() }}</a></p>
@if ($project->isTender())<section id="baxis" style="margin-top:0"><div class="head"><h1>Əraziyə baxış</h1>@if ($visit)<a class="btn" href="{{ $visit }}">Baxış yaz</a>@endif</div>
@include('preparations.visits')</section>
@else
<div class="head"><h1>Hazırlıq işləri</h1>@if ($edits && $works->isNotEmpty())<div class="actions"><a class="btn" href="{{ route('preparations.create', $project->id) }}">İş əlavə et</a><a class="btn quiet" href="{{ route('preparations.pick', $project->id) }}">Hazır siyahıdan götür</a></div>@endif</div>
@if ($works->isEmpty())<p class="empty">Hələ hazırlıq işi yazılmayıb.{{ $edits ? ' Şirkətin hazır siyahısını götürün: giriş yolu, elektrik, anbar, briqadalar və başqaları. Sonra lazım olmayanı çıxarın.' : '' }}</p>
@if ($edits)<div class="actions" style="margin-top:14px"><a class="btn" href="{{ route('preparations.pick', $project->id) }}">Hazır siyahıdan götür</a><a class="btn quiet" href="{{ route('preparations.create', $project->id) }}">Özüm yazım</a></div>@endif
@else
<dl class="sums small">@foreach (['Açıq iş' => $counts->only(['new', 'working', 'late'])->sum(), 'Vaxtı keçib' => $counts->get('late', 0), 'Hazırdır' => $counts->get('done', 0)] as $name => $count)<div><dt>{{ $name }}</dt><dd class="{{ $count && $name === 'Vaxtı keçib' ? 'loss' : '' }}">{{ $count }}</dd></div>@endforeach
@if ($cost)<div><dt>Plan xərci</dt><dd>{{ azn($cost) }} AZN @if ($unknown)<span class="partial">{{ $unknown }} işin xərci məlum deyil</span>@endif</dd></div>@endif</dl>
@foreach (App\Models\Preparation::AREAS as $area => $name)@if ($list = $areas->get($area))<section id="{{ App\Models\Preparation::PARTS[$area] }}"><h2>{{ $name }}</h2>
@include('partials.said', ['at' => App\Models\Preparation::PARTS[$area]])
@include('preparations.rows')</section>@endif
@endforeach
@endif

<section id="baxis"><div class="head"><h2>Əraziyə baxış</h2>@if ($visit)<a class="btn quiet" href="{{ $visit }}">Baxış yaz</a>@endif</div>
@include('preparations.visits')</section>

@can('edit-preparations')<section id="saxla"><h2>Hazır siyahılar</h2>
@include('partials.said', ['at' => 'saxla'])
<p>Bu layihənin işlərini siyahı kimi saxlayıb başqa layihədə götürmək olar. Siyahıya yalnız işlərin adı düşür.</p>
<div class="actions">@if ($works->isNotEmpty())@php($bag = $errors->getBag('saxla'))<details class="more" style="margin-top:0" @if ($bag->any()) open @endif><summary class="btn quiet">Siyahı kimi saxla</summary>
<form method="post" action="{{ route('preparations.keep', $project->id) }}">@csrf<div class="field @if ($bag->any()) bad @endif"><label for="name">Siyahının adı</label><input id="name" name="name" value="{{ $bag->any() ? old('name') : '' }}" maxlength="100" required placeholder="Məsələn: şəhərdə ofis binası">@foreach ($bag->all() as $message)<p class="wrong" role="alert">{{ $message }}</p>@endforeach</div>
<button class="btn quiet">Saxla</button></form></details>@endif<a class="btn quiet" href="{{ route('preparations.templates') }}">Şirkətin siyahıları</a></div></section>@endcan
@endif
@endsection
