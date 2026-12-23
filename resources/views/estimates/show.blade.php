@extends('layout')
@section('title', 'Smeta '.$estimate->number)
@section('content')
@php($sale = auth()->user()->seesSale())
@php($costs = auth()->user()->seesCosts())
<p class="crumb"><a href="{{ route('projects.show', $project->id) }}">{{ $project->title() }}</a></p>
<div class="head"><div><h1>Smeta {{ $estimate->number }}</h1><p class="hint">{{ collect([$estimate->dated_on?->format('d.m.Y'), $estimate->vat])->filter()->implode(', ') }}. Yüklədi: {{ $estimate->user->full_name }}</p></div>@if ($costs)<a class="btn quiet" href="{{ route('estimates.file', $estimate->id) }}">Excel faylı</a>@endif</div>
<form class="filter" method="get" role="search">
  <input name="q" value="{{ $query }}" placeholder="Ad, kod və ya marka" aria-label="Axtarış">
  <select name="site" aria-label="Bina"><option value="">Bütün binalar</option>@foreach ($sites as $site)<option value="{{ $site->code }}" @selected($site->code === $chosen)>{{ $site->code }} {{ $site->name }}</option>@endforeach</select>
  <button class="btn">Axtar</button>@if ($query !== '' || $chosen !== '')<a class="btn quiet" href="{{ route('estimates.show', $estimate->id) }}">Təmizlə</a>@endif
</form>
@if ($sale) @include('partials.totals') @endif
<p class="hint">{{ $total->count }} mövqe @if ($lines->hasPages() && $lines->isNotEmpty())(burada {{ $lines->firstItem() }}–{{ $lines->lastItem() }})@endif</p>
@if ($lines->isEmpty())<p class="empty">Uyğun mövqe tapılmadı.</p>@else
<table class="grid"><thead><tr><th>Kod</th><th>Ad</th><th class="n">Miqdar</th>@if ($sale)<th class="n">Satış</th>@endif @if ($costs)<th class="n">Alış</th><th class="n">İşçilik</th>@endif @if ($sale)<th class="n">Məbləğ</th>@endif @if ($costs)<th class="n">Mənfəət</th>@endif</tr></thead><tbody>
@foreach ($lines as $line)<tr>
<td class="code">{{ $line->code() }}</td>
<td class="what"><strong>{{ $line->name }}</strong><span class="hint">{{ collect([$line->section, $line->spec])->filter()->implode(', ') }}</span></td>
<td class="n" data-l="Miqdar">{{ qty($line->quantity) }} {{ $line->unit }}</td>
@if ($sale)<td class="n" data-l="Satış">{{ azn($line->sale_price) }}</td>@endif
@if ($costs)<td class="n" data-l="Alış">@if ($line->purchase_price === null)<span class="unknown">{{ $line->kind === 'work' ? '–' : 'məlum deyil' }}</span>@else{{ azn($line->purchase_price) }}@endif</td>
<td class="n" data-l="İşçilik">@if ($line->labor_price === null)<span class="unknown">məlum deyil</span>@else{{ azn($line->labor_price) }}@endif</td>@endif
@if ($sale)<td class="n" data-l="Məbləğ">{{ azn($line->saleTotal()) }}</td>@endif
@if ($costs)@php($profit = $line->profit())<td class="n {{ $profit?->isNegative() ? 'loss' : '' }}" data-l="Mənfəət">@if ($profit === null)<span class="unknown">natamam</span>@else{{ azn($profit) }}@endif</td>@endif
</tr>@endforeach</tbody></table>
@include('partials.pages', ['list' => $lines, 'back' => 'Əvvəlki səhifə', 'next' => 'Növbəti səhifə'])@endif
@endsection
