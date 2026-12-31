@extends('layout')
@section('title', $receipt->title())
@section('content')
@php($costs = auth()->user()->seesCosts())
@php($live = $receipt->lines->contains(fn ($line) => $line->movement && ! $line->movement->reversal))
@php($keeps = auth()->user()->keepsStock() && ! $project->isClosed())
@php($direct = $receipt->lines->contains(fn ($line) => $line->uses->isNotEmpty()))
@php($orders = auth()->user()->seesPurchases() ? $receipt->lines->pluck('orderLine.order')->filter()->unique('id') : collect())
<p class="crumb"><a href="{{ route('stock', $project->id) }}">{{ $project->title() }}, anbar</a></p>
<div class="head"><div><h1>{{ $receipt->title() }}</h1><p class="hint">{{ $receipt->sourceText() }}, {{ $receipt->received_on->format('d.m.Y') }}. Qəbul etdi: {{ $receipt->user->full_name }}</p></div><span class="tag {{ $live ? 'active' : 'loss' }}">{{ $live ? 'Təsdiqlənib' : 'Ləğv edilib' }}</span></div>
@foreach ($orders as $order)<p><a href="{{ route('orders.show', $order->id) }}">{{ $order->title() }}</a></p>@endforeach
<table class="grid"><thead><tr><th>Kod</th><th>Material</th><th class="n">Gəlib</th>@if ($costs)<th class="n">Alış qiyməti</th>@endif<th>Vəziyyət</th></tr></thead><tbody>
@foreach ($receipt->lines as $line)@php($item = $line->item())<tr>
<td class="code"><a class="code" href="{{ route('stock.item', [$project->id, $item->ref()]) }}">{{ $item->code() }}</a></td><td class="what">@include('partials.item')@if ($line->orderLine && $orders->count() > 1)<span class="hint">{{ $line->orderLine->order->title() }}</span>@endif @if ($line->approval)<span class="{{ $line->fits ? 'hint' : 'wrong' }}">{{ $line->fits ? "Sifarişçinin təsdiqlədiyi məhsula uyğundur: {$line->approval->name()}" : "Sifarişçinin təsdiqlədiyi məhsuldan ({$line->approval->name()}) fərqlənir: {$line->misfit}" }}</span>@endif @if ($line->uses->isNotEmpty())<span class="hint">Dərhal istifadə olunub: {{ $line->usesText() }}</span>@endif</td>
<td class="n" data-l="Gəlib">{{ qty($line->quantity) }} {{ $item->unit }}</td>
@if ($costs)@php($price = isset($prices[$line->id]) ? $prices[$line->id]->price : $line->price)<td class="n" data-l="Alış qiyməti">@if ($receipt->source === 'customer')<span class="hint">sifarişçinin materialı</span>@elseif ($price === null)<span class="unknown">məlum deyil</span>@else{{ price($price) }}@if (isset($prices[$line->id]) && $prices[$line->id]->isInvoiced) <span class="hint">invoysdan</span>@endif @endif</td>@endif
<td>@if ($line->movement?->reversal)<span class="tag loss">Ləğv edilib: {{ $line->movement->reversal->reason }}</span>@else<span class="tag active">{{ $line->usedAtOnce()->isEqualTo($line->quantity) ? 'Dərhal istifadə olunub' : 'Anbara alınıb' }}</span>@endif</td></tr>@endforeach</tbody></table>
<section><h2>Qaimə</h2>@if ($receipt->attachments->isEmpty())<p class="hint">Fayl əlavə edilməyib.</p>@elseif (auth()->user()->seesWaybills())@include('partials.files', ['files' => $receipt->attachments])
@else<p class="hint">Fayl əlavə edilib. Qaimədə qiymətlər var, ona görə o, hamıya açıq deyil.</p>@endif
@if ($keeps)<form class="narrow left" style="margin-top:14px" method="post" enctype="multipart/form-data" action="{{ route('receipts.attach', $receipt->id) }}">@csrf
@include('partials.input', ['name' => 'photo', 'label' => 'Qaimənin fotosu', 'type' => 'file', 'hint' => 'JPG, PNG və ya PDF, 10 MB-a qədər.', 'extra' => ['accept' => 'image/jpeg,image/png,application/pdf']])<button class="btn quiet">Faylı əlavə et</button></form>@endif</section>
@if ($keeps && $live)@include('partials.danger', ['bag' => 'cancel', 'action' => route('receipts.cancel', $receipt->id), 'text' => 'Qəbulu ləğv et', 'question' => ($direct ? 'Dərhal istifadə geri alınacaq, material anbardan çıxarılacaq.' : 'Material anbardan çıxarılacaq.').' Qəbulun özü tarixçədə qalır.', 'yes' => 'Bəli, qəbulu ləğv et'])@endif
@endsection
