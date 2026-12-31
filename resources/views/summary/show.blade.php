@extends('layout')
@section('title', $title)
@section('content')
{{-- Whatever is chosen goes along: each report takes what it knows, and the rest is still there on the way back. --}}
@if (count($open) > 1)<nav class="tabs" aria-label="Hesabatlar">@foreach ($open as $other => [$name, , , $route])<a href="{{ route("summary.{$route}", $choice->with()) }}" @if ($other === $key) aria-current="page" @endif>{{ $name }}</a>@endforeach</nav>@endif
<h1>{{ $title }}</h1>
@if ($rows)<p class="hint">{{ implode('. ', $report->words()) }}</p>@endif
{{-- The first figure comes before everything that can be chosen: on a phone nobody has to look for it. --}}
@if ($rows?->isNotEmpty() && ($sums = $table->top()))<dl class="sums small">@foreach ($sums as $name => $sum)<div><dt>{{ $name }}</dt><dd><span class="fig">{{ azn($sum) }}</span>@if (in_array($name, $table->partial, true)) <span class="partial">natamam</span>@endif</dd></div>@endforeach</dl>@endif
@if ($report instanceof App\Support\Summary\CostsReport && $report->isPart())<p class="crumb"><a href="{{ route('summary.costs', $choice->with(['nov' => null, 'movqe' => null, 'movqesiz' => null])) }}">Bütün növlər</a></p>@endif
@if ($key === 'plan-fakt' && $choice->site && auth()->user()->seesCosts())<p class="crumb"><a href="{{ route('summary.costs', ['layihe' => $choice->project->id, 'bina' => $choice->site->code, 'dovr' => 'butun']) }}">Bu binanın bütün xərcləri</a></p>@endif
@if ($table?->reasons)@include('projects.reasons', ['reasons' => $table->reasons])@endif
@includeWhen($report->hasDays(), 'summary.days')
@include('summary.filter')
@if ($rows?->isEmpty())<p class="empty">{{ $key === 'plan-fakt' && ! $choice->project ? 'Layihə seçin.' : 'Seçdiyiniz dövrdə heç nə yoxdur. Başqa dövr və ya layihə seçin.' }}</p>@elseif ($rows)
<div class="actions" style="margin-bottom:16px"><a class="btn" href="{{ route('summary.excel', [$key, ...$choice->with()]) }}">Excel-də götür</a><a class="btn quiet" href="{{ route('summary.print', [$key, ...$choice->with()]) }}">Çap et</a></div>
{{-- Whoever leafs through a long list has seen the buildings already. --}}
@includeWhen($key === 'xercler' && $rows->onFirstPage() && ($buildings = $report->buildings()) !== [], 'summary.buildings', ['buildings' => $buildings ?? []])
@include('summary.table')
@include('partials.pages', ['list' => $rows, 'back' => 'Əvvəlki səhifə', 'next' => 'Növbəti səhifə'])
@foreach ($table->remarks as $text)<p class="hint">{{ $text }}</p>@endforeach
@if ($report instanceof App\Support\Summary\CostsReport && ($asks = $report->asks()))<p><a href="{{ $asks }}">“Eyni işdir?” sualına cavab ver</a></p>@endif @endif
@endsection
