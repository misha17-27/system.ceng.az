@extends('layout')
@section('title', 'Eyni şərtlərlə daha biri')
@section('content')
<div class="narrow"><p class="crumb"><a href="{{ route('deals.show', $deal->id) }}">{{ $deal->performer->name }}</a></p>
<h1>Eyni şərtlərlə daha biri</h1><p>Yalnız kim olduğunu yazın. Qalan hər şey belə olacaq:</p>
<dl class="facts"><div><dt>Haqqı necə hesablanır?</dt><dd>{{ $deal->kindName() }}</dd></div>@if ($deal->line || $deal->title)<div><dt>Nə iş görür?</dt><dd>{{ $deal->work() }}</dd></div>@endif
@if ($deal->isCompared())<div><dt>Həcm</dt><dd>{{ $deal->performer->name }} ilə eyni işi bölüşəcək. Ayrıca həcm yazılmır.</dd></div>@endif</dl>
<form method="post" action="{{ route('deals.create', $project->id) }}">@csrf @include('partials.once')<input type="hidden" name="kimi" value="{{ $deal->id }}">
@include('deals.whom', ['kind' => $deal->kind])
@include('partials.input', ['name' => 'starts_on', 'label' => 'İlk iş günü', 'type' => 'date', 'value' => $day->format('Y-m-d')])
<div class="actions"><button class="btn">Razılaşmanı yaz</button><a class="btn quiet" href="{{ route('deals.show', $deal->id) }}">Geri</a></div></form></div>
@endsection
