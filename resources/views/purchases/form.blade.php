@extends('layout')
@section('title', 'Təchizatçıya sifariş')
@section('content')
<p class="crumb"><a href="{{ route('purchases') }}">Satınalma</a></p>
<h1>{{ $order->exists ? $order->title() : 'Təchizatçıya yeni sifariş' }}</h1><p class="hint">{{ $project->title() }}@if ($order->exists), qaralama @endif</p>
@error('lines')<p class="note error" role="alert">{{ $message }}</p>@enderror
@if ($lines->isEmpty())<p class="empty">Bu layihədə satın alınmalı material yoxdur. Əvvəlcə sahədən gələn sifarişlər üzrə qərar verin.</p>@else
<form method="post" action="{{ $order->exists ? route('orders.update', $order->id) : route('orders.store', $project->id) }}">@csrf @if ($order->exists)@method('put')<input type="hidden" name="version" value="{{ $version }}">@endif @include('partials.once')
<button class="first" name="action" value="draft" tabindex="-1" aria-hidden="true">Qaralama</button>
<div class="narrow left">@include('partials.input', ['name' => 'supplier_id', 'label' => 'Təchizatçı', 'value' => $order->supplier_id, 'options' => ['' => 'Seçin'] + $suppliers->all()])</div>
<h2>Nə alırsınız?</h2>
@if ($errors->has('lines.*'))<p class="note error" role="alert">Qırmızı xanaları düzəldin.</p>@endif
<table class="grid"><thead><tr><th>Seçin</th><th>Material</th><th class="n">Almaq lazımdır</th><th>Miqdar</th><th>Qiymət, AZN</th></tr></thead><tbody>
@foreach ($lines as $line)@php($item = $line->item())@php($mine = $inOrder->get($line->id))@php($key = "lines.{$line->id}")<tr>
<td><label class="check"><input type="checkbox" name="lines[{{ $line->id }}][on]" value="1" @checked(old() ? old("{$key}.on") : ($mine || $lines->count() === 1))> <span class="code">{{ $item->code() }}</span></label></td>
<td class="what">@include('partials.item')<span class="hint">Sifariş № {{ $line->request->number }}, {{ $line->needed_on->format('d.m.Y') }} tarixinə @if ($line->forSite), {{ $line->forSite->name }} üçün @endif</span>
@if ($line->needed->isLessThan($line->left))<span class="hint">Sifariş üzrə {{ qty($line->left) }} {{ $item->unit }} qalıb, amma {{ $line->needed->isZero() ? 'bu daha lazım deyil' : 'indi cəmi '.qty($line->needed)." {$item->unit} lazımdır" }}.</span>@endif
<input type="hidden" name="lines[{{ $line->id }}][agreed]" value="{{ $clearance->inForce($item)?->id ?? 0 }}">@includeWhen($clearance->state($item) !== 'free', 'approvals.state')@if ($approval = $clearance->inForce($item))@if ($approval->product()->price !== null && auth()->user()->seesAgreedPrices())<span class="hint">Razılaşdırılan qiymət: {{ price($approval->product()->price) }} AZN</span>@endif
@if ($clearance->newer($item)?->isWaiting())<label class="check"><input type="checkbox" name="lines[{{ $line->id }}][former]" value="1" @checked(old("{$key}.former") && (int) old("{$key}.agreed") === $approval->id)> <span>Əvvəl təsdiqlənmiş məhsulu alıram: {{ $approval->name() }}</span></label>@endif @endif
@foreach (['approval', 'former'] as $why)@error("{$key}.{$why}")<p class="wrong" role="alert">{{ $message }}</p>@enderror @endforeach</td>
<td class="n" data-l="Almaq lazımdır">{{ qty($line->needed) }} {{ $item->unit }}</td>
<td class="n edit">@include('partials.cell', ['key' => "{$key}.quantity", 'label' => "Miqdar, {$item->unit}", 'value' => str_replace("\u{00A0}", '', qty($mine?->quantity ?? $line->needed))])
@if ($errors->has("{$key}.excess_reason") || old("{$key}.excess_reason") || $mine?->excess_reason)@include('partials.cell', ['key' => "{$key}.excess_reason", 'label' => 'Artıq almağın səbəbi', 'value' => $mine?->excess_reason, 'number' => false])@endif</td>
<td class="n edit">@include('partials.cell', ['key' => "{$key}.price", 'label' => "1 {$item->unit} üçün qiymət, AZN", 'value' => str_replace("\u{00A0}", '', qty($mine?->price))])</td>
</tr>@endforeach</tbody></table>
<p class="hint">Qiyməti hələ bilmirsinizsə, boş saxlayın.</p>
<div class="narrow left" style="margin-top:20px">
@include('partials.input', ['name' => 'expected_on', 'label' => 'Nə vaxt gələcək?', 'type' => 'date', 'value' => $order->expected_on?->format('Y-m-d'), 'optional' => true])
@include('partials.input', ['name' => 'delivery_cost', 'label' => 'Çatdırılma, AZN', 'value' => $order->delivery_cost === null ? '' : str_replace("\u{00A0}", '', azn($order->delivery_cost)), 'optional' => true, 'extra' => ['inputmode' => 'decimal']])
@include('partials.input', ['name' => 'terms', 'label' => 'Ödəniş şərtləri', 'value' => $order->terms, 'optional' => true, 'hint' => 'Məsələn: 30 gün sonra', 'extra' => ['maxlength' => 300]])
<div class="actions"><button class="btn" name="action" value="place">Sifariş ver</button><button class="btn quiet" name="action" value="draft">Qaralama saxla</button></div></div></form>@endif
@if ($order->exists)@include('partials.danger', ['bag' => 'cancel', 'action' => route('orders.cancel', $order->id), 'text' => 'Qaralamanı ləğv et', 'question' => 'Bu qaralama lazım deyil?', 'yes' => 'Bəli, ləğv et'])@endif
@endsection
