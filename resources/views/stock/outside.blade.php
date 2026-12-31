@extends('layout')
@section('title', $title)
@section('content')
<p class="crumb"><a href="{{ route('projects.show', $project->id) }}">{{ $project->title() }}</a></p>
<h1>{{ $title }}</h1>
@if ($rows->isEmpty())<p class="empty">Smetadan kənar material yoxdur. Smetada olmayan material sifariş ediləndə və ya alınanda burada görünəcək.</p>@else
@if ($sums = $table->top())<dl class="sums small">@foreach ($sums as $name => $sum)<div><dt>{{ $name }}</dt><dd><span class="fig">{{ azn($sum) }}</span>@if (in_array($name, $table->partial, true)) <span class="partial">natamam</span>@endif</dd></div>@endforeach</dl>@endif
<div class="actions" style="margin-bottom:16px"><a class="btn" href="{{ route('extras.excel', $project->id) }}">Excel-də götür</a></div>
@include('summary.table')
@include('partials.pages', ['list' => $rows, 'back' => 'Əvvəlki səhifə', 'next' => 'Növbəti səhifə'])
@foreach ($table->remarks as $text)<p class="hint">{{ $text }}</p>@endforeach @endif
@endsection
