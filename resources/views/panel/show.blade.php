@extends('layout')
@section('title', App\Support\Control\Panel::FIGURES[$what])
@section('content')
<p class="crumb"><a href="{{ route('panel', $project->isClosed() ? ['hal' => 'bagli'] : []) }}">Rəhbər paneli</a></p>
<h1>{{ App\Support\Control\Panel::FIGURES[$what] }}</h1><p class="hint"><a href="{{ route('projects.show', $project->id) }}">{{ $project->title() }}</a></p>
<dl class="sums"><div><dt>{{ $what === 'gecikme' ? 'Say' : ($what === 'icra' ? 'Faiz' : 'Cəmi, AZN') }}</dt><dd>@include('panel.figure')</dd></div>
@if ($what === 'icra')<div><dt>Görülən iş, AZN</dt><dd>{{ azn($panel->progress()->done) }}</dd></div><div><dt>Smetalar üzrə, AZN</dt><dd>{{ azn($panel->progress()->plan) }}</dd></div>@endif
@if ($what === 'maya')@php($wages = $panel->money()->wages)<div><dt>İşlədilən material, AZN</dt><dd>@if (($used = $panel->money()->used()) === null)<span class="unknown">məlum deyil</span>@else{{ azn($used) }}@endif</dd></div><div><dt>Ustalar və texnika, AZN</dt><dd>{{ azn($wages->accrued) }}</dd></div>
@if ($wages->montage->isPositive())<div><dt>İnvoyslardakı montaj, AZN</dt><dd>{{ azn($wages->montage) }}</dd></div>@endif<div><dt>Əlavə xərclər, AZN</dt><dd>{{ azn($panel->money()->expenses) }}</dd></div>@endif
@foreach (['odenilib' => 'paid', 'borc' => 'debt'][$what] ?? null ? $panel->money()->parts : [] as $name => $part)<div><dt>{{ $panel->money()::PARTS[$name] }}, AZN</dt><dd>{{ azn($part->{['odenilib' => 'paid', 'borc' => 'debt'][$what]}) }}</dd></div>@endforeach</dl>
@if ($what === 'maya' && $wages->twice->isPositive())<p class="note warning">Təkrar ola bilər: {{ azn($wages->twice) }} AZN. Təchizatçının invoysundakı montaj ilə ustanın gördüyü iş eyni ola bilər.@unless ($project->isClosed()) <a href="{{ route('deals', $project->id) }}#ne-etmeli">“Eyni işdir?” sualına cavab verin</a>.@endunless</p>@endif
@if ($unknown)<p class="note warning">Natamam hesab: {{ $unknown }} materialın alış qiyməti məlum deyil və cəmə daxil edilməyib.</p>@endif
@if ($partly)<p class="note warning">{{ $partly }} materialın bəzi qəbullarının qiyməti məlum deyil. Dəyəri qiyməti məlum olan qəbulların orta qiyməti ilə hesablanıb.</p>@endif
@if ($what === 'maya' && ($reasons = $panel->money()->undone())->isNotEmpty())<div class="note warning" style="margin-bottom:16px">Natamam hesab, çünki:<ul>@include('deals.reasons')</ul></div>@endif
@if ($buildings->isNotEmpty())<h2>Binalar üzrə işlədilən material, AZN</h2>
<dl class="sums small">@foreach ($buildings as $building)<div><dt>{{ $building['name'] }}</dt><dd>@if ($building['value'] === null)<span class="unknown">məlum deyil</span>@else{{ azn($building['value']) }}@if ($building['isPartial']) <span class="partial">natamam</span>@endif @endif</dd></div>@endforeach</dl>
<h2>Nədən yaranıb</h2>@endif
<div>@forelse ($rows as $row)@php($tag = $row['url'] ? 'a' : 'div')
<{{ $tag }} class="row" @if ($row['url']) href="{{ $row['url'] }}" @endif><strong>{{ $row['title'] }}</strong><span class="hint">{{ value($row['hint']) }}@foreach (value($row['links'] ?? []) as $url => $text)@if ($loop->first)<br>Hesabatlar: @endif<a href="{{ $url }}">{{ $text }}</a>@unless ($loop->last), @endunless @endforeach</span>
@if (array_key_exists('value', $row))<b>@if ($row['value'] === null)<span class="unknown">qiymət məlum deyil</span>@else{{ azn($row['value']) }}@endif</b>@endif</{{ $tag }}>
@empty<p class="empty">{{ $what === 'gecikme' ? 'Gecikmə yoxdur.' : 'Hələ əməliyyat yoxdur.' }}</p>@endforelse</div>
@include('partials.pages', ['list' => $rows, 'back' => 'Əvvəlki səhifə', 'next' => 'Növbəti səhifə'])
@endsection
