@extends('layout')
@section('title', 'Binalara ayır')
@section('content')
<p class="crumb"><a href="{{ route('stock.item', [$project->id, $item->ref()]) }}">{{ $item->code() }} {{ $item->name }}</a></p>
<h1>Binalara ayır</h1>
<p>Hər bina üçün anbarda nə qədər saxlanacağını yazın. Bir bina üçün ayrılmış material başqa binaya verilmir.</p>
@if ($warning)<p class="note warning">{{ $warning->risk }}.</p>@endif
@foreach ($owners as $owner => $name)
@if (count($owners) > 1 || $owner === 'customer')<h2>{{ $name }}</h2>@endif
<dl class="sums small"><div><dt>Anbarda</dt><dd>{{ qty($kept->stock->at('stock', $owner)) }} {{ $item->unit }}</dd></div><div><dt>Binalara ayrılıb</dt><dd>{{ qty($kept->total($owner)) }} {{ $item->unit }}</dd></div><div><dt>Sərbəst</dt><dd>{{ qty($kept->free($owner)) }} {{ $item->unit }}</dd></div></dl>
@php($claimed = $kept->claimed('any', $owner))@if ($claimed->isPositive())<p class="hint">Sifarişlər üçün {{ qty($claimed) }} {{ $item->unit }} ayrılıb. Binalara cəmi {{ qty($kept->stock->at('stock', $owner)->minus($claimed)) }} {{ $item->unit }} ayırmaq olar. <a href="{{ route('stock.item', [$project->id, $item->ref()]) }}#rezerv">Sifarişlərə bax</a></p>@endif @endforeach
@if ($wanted)<p class="note">Xanalar iş qrafikinə görə dolduruldu: sərbəst material əvvəl işi tez başlayan binaya verilir. Yoxlayın və saxlayın.</p>@endif
@if ($fills)<p><a class="btn quiet" href="{{ route('stock.reserve', [$project->id, $item->ref(), 'qrafik' => 1]) }}">Qrafikə görə doldur</a></p>@endif
<form method="post" action="{{ route('stock.reserve', [$project->id, $item->ref()]) }}">@csrf @include('partials.once') @include('partials.mark')
@error('kept')<p class="note error" role="alert" tabindex="-1" autofocus>{{ $message }}</p>@enderror
<table class="grid"><thead><tr><th>Bina</th><th class="n">Qrafikə görə lazımdır</th><th class="n">Sahədə var</th><th class="n">Sifarişlər üçün ayrılıb</th>@foreach ($owners as $owner => $name)<th class="n">{{ count($owners) > 1 ? ($owner === 'company' ? 'Şirkətin materialı' : 'Sifarişçinin materialı') : 'Ayrılsın' }}, {{ $item->unit }}</th>@endforeach</tr></thead><tbody>
@foreach ($rows as $row)<tr><td class="what"><strong>{{ $row->site->name }}</strong>@if ($row->first)<span class="hint">{{ $row->first->neededOn()->format('d.m.Y') }} tarixinə, {{ $row->first->work->task->title }}</span>@else<span class="hint">Qrafikdə bu material yoxdur</span>@endif @if ($row->beside->isPositive())<span class="hint">Başqa kodla bu bina üçün {{ qty($row->beside) }} {{ $item->unit }} var</span>@endif</td>
@if ($row->first)<td class="n" data-l="Qrafikə görə lazımdır">{{ qty($row->needed) }} {{ $item->unit }}</td>@else<td></td>@endif<td class="n" data-l="Sahədə var">{{ qty($row->held) }} {{ $item->unit }}</td><td class="n" data-l="Sifarişlər üçün ayrılıb">{{ qty($row->claimed) }} {{ $item->unit }}</td>
@foreach ($owners as $owner => $name)@php([$box, $now] = ["kept.{$owner}.{$row->site->id}", box($kept->aside($row->site->id, $owner))])@php($filled = $wanted ? box($wanted[$owner][$row->site->id]) : $now)<td class="n edit">@include('partials.cell', ['key' => $box, 'label' => $row->site->name.(count($owners) > 1 ? ($owner === 'company' ? ', şirkətin' : ', sifarişçinin') : '').", {$item->unit}", 'value' => $filled])@if ((Arr::has(old(), $box) ? old($box) : $filled) !== $now)<span class="hint">indi ayrılıb: {{ $now }} {{ $item->unit }}</span>@endif</td>@endforeach</tr>@endforeach
</tbody></table>
<div class="narrow left" style="margin-top:20px">@include('partials.input', ['name' => 'reason', 'label' => 'Səbəb', 'optional' => true, 'hint' => 'Rezervi azaldırsınızsa, səbəbini yazın.', 'extra' => ['maxlength' => 300]])
<button class="btn wide">Yadda saxla</button></div></form>
@endsection
