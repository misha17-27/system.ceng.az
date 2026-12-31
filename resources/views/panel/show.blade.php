@extends('layout')
@section('title', App\Support\Control\Panel::FIGURES[$what])
@section('content')
<p class="crumb"><a href="{{ route('panel', $project->isClosed() ? ['hal' => 'bagli'] : []) }}">Rəhbər paneli</a></p>
<h1>{{ App\Support\Control\Panel::FIGURES[$what] }}</h1><p class="hint"><a href="{{ route('projects.show', $project->id) }}">{{ $project->title() }}</a></p>
<dl class="sums"><div><dt>{{ $what === 'gecikme' ? 'Say' : ($what === 'icra' ? 'Faiz' : 'Cəmi, AZN') }}</dt><dd>@include('panel.figure')</dd></div>
@if ($what === 'icra')<div><dt>Görülən iş, AZN</dt><dd>{{ azn($panel->progress()->done) }}</dd></div><div><dt>Smetalar üzrə, AZN</dt><dd>{{ azn($panel->progress()->plan) }}</dd></div>@endif
@foreach (['odenilib' => 'paid', 'borc' => 'debt'][$what] ?? null ? $panel->money()->parts : [] as $name => $part)<div><dt>{{ $panel->money()::PARTS[$name] }}, AZN</dt><dd>{{ azn($part->{['odenilib' => 'paid', 'borc' => 'debt'][$what]}) }}</dd></div>@endforeach</dl>
@if ($what === 'icra' && ($planned = $panel->planned()))<p class="hint">Qrafik üzrə bu günə {{ qty($planned) }}% görülməlidir.@if ($unplanned = $panel->unplanned()) Qrafikdə olmayan mövqelər: {{ $unplanned->count }}, satışı {{ azn($unplanned->sale) }} AZN. Onlar bu faizdə nəzərə alınmayıb.@endif</p>@endif
<div>@forelse ($rows as $row)@php($tag = $row['url'] ? 'a' : 'div')
<{{ $tag }} class="row" @if ($row['url']) href="{{ $row['url'] }}" @endif><strong>{{ $row['title'] }}</strong><span class="hint">{{ value($row['hint']) }}@foreach (value($row['links'] ?? []) as $url => $text)@if ($loop->first)<br>Hesabatlar: @endif<a href="{{ $url }}">{{ $text }}</a>@unless ($loop->last), @endunless @endforeach</span>
@if (array_key_exists('value', $row))<b>@if ($row['value'] === null)<span class="unknown">qiymət məlum deyil</span>@else{{ azn($row['value']) }}@endif</b>@endif</{{ $tag }}>
@empty<p class="empty">{{ $what === 'gecikme' ? 'Gecikmə yoxdur.' : 'Hələ əməliyyat yoxdur.' }}</p>@endforelse</div>
@include('partials.pages', ['list' => $rows, 'back' => 'Əvvəlki səhifə', 'next' => 'Növbəti səhifə'])
@endsection
