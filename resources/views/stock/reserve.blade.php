@extends('layout')
@section('title', 'Binalara ayır')
@section('content')
<p class="crumb"><a href="{{ route('stock.item', [$project->id, $item->ref()]) }}">{{ $item->code() }} {{ $item->name }}</a></p>
<h1>Binalara ayır</h1>
<p>Hər bina üçün anbarda nə qədər saxlanacağını yazın. Bir bina üçün ayrılmış material başqa binaya verilmir.</p>
@foreach ($owners as $owner => $name)
@if (count($owners) > 1 || $owner === 'customer')<h2>{{ $name }}</h2>@endif
<dl class="sums small"><div><dt>Anbarda</dt><dd>{{ qty($kept->stock->at('stock', $owner)) }} {{ $item->unit }}</dd></div><div><dt>Binalara ayrılıb</dt><dd>{{ qty($kept->total($owner)) }} {{ $item->unit }}</dd></div><div><dt>Sərbəst</dt><dd>{{ qty($kept->free($owner)) }} {{ $item->unit }}</dd></div></dl>@endforeach
@if ($wanted)<p class="note">Xanalar iş qrafikinə görə dolduruldu: sərbəst material əvvəl işi tez başlayan binaya verilir. Yoxlayın və saxlayın.</p>@endif
@if ($fills)<p><a class="btn quiet" href="{{ route('stock.reserve', [$project->id, $item->ref(), 'qrafik' => 1]) }}">Qrafikə görə doldur</a></p>@endif
<form method="post" action="{{ route('stock.reserve', [$project->id, $item->ref()]) }}">@csrf @include('partials.once')<input type="hidden" name="version" value="{{ $version }}">
@error('kept')<p class="note error" role="alert">{{ $message }}</p>@enderror
<table class="grid"><thead><tr><th>Bina</th><th class="n">Qrafikə görə lazımdır</th><th class="n">Sahədə var</th><th class="n">Sifarişlər üçün ayrılıb</th>@foreach ($owners as $owner => $name)<th class="n">{{ count($owners) > 1 ? ($owner === 'company' ? 'Şirkətin materialı' : 'Sifarişçinin materialı') : 'Ayrılsın' }}, {{ $item->unit }}</th>@endforeach</tr></thead><tbody>
@foreach ($rows as $row)<tr><td class="what"><strong>{{ $row->site->name }}</strong>@if ($row->first)<span class="hint">{{ $row->first->neededOn()->format('d.m.Y') }} tarixinə, {{ $row->first->work->task->title }}</span>@else<span class="hint">Qrafikdə bu material yoxdur</span>@endif</td>
<td class="n" data-l="Qrafikə görə lazımdır">{{ $row->first ? qty($row->needed)." {$item->unit}" : '' }}</td><td class="n" data-l="Sahədə var">{{ qty($row->held) }} {{ $item->unit }}</td><td class="n" data-l="Sifarişlər üçün ayrılıb">{{ qty($row->claimed) }} {{ $item->unit }}</td>
@foreach ($owners as $owner => $name)<td class="n edit">@include('partials.cell', ['key' => "kept.{$owner}.{$row->site->id}", 'label' => $row->site->name.(count($owners) > 1 ? ($owner === 'company' ? ', şirkətin' : ', sifarişçinin') : '').", {$item->unit}", 'value' => box($wanted[$owner][$row->site->id] ?? $kept->aside($row->site->id, $owner))]){{-- The boxes have what was typed or filled in, and not what is saved. --}}@if ($wanted || $errors->any())<span class="hint">indi ayrılıb: {{ qty($kept->aside($row->site->id, $owner)) }} {{ $item->unit }}</span>@endif</td>@endforeach</tr>@endforeach
</tbody></table>
<div class="narrow left">@include('partials.input', ['name' => 'reason', 'label' => 'Səbəb', 'optional' => true, 'hint' => 'Rezervi azaldırsınızsa, səbəbini yazın.', 'extra' => ['maxlength' => 300]])
<button class="btn wide">Yadda saxla</button></div></form>
@endsection
