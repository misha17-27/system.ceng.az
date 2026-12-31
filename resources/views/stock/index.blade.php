@extends('layout')
@section('title', 'Anbar')
@section('content')
@php($costs = auth()->user()->seesCosts())
@php($open = ! $project->isClosed())
<p class="crumb"><a href="{{ route('projects.show', $project->id) }}">{{ $project->title() }}</a></p>
@php($receives = $open && auth()->user()->keepsStock())
<div class="head"><h1>Anbar</h1>@if ($receives || $hasExtras)<div class="actions">@if ($receives)<a class="btn" href="{{ route('receipts.create', $project->id) }}">Material qəbul et</a>@endif @if ($hasExtras)<a class="btn quiet" href="{{ route('extras', $project->id) }}">Smetadan kənar materiallar</a>@endif</div>@endif</div>
@if ($waiting->isNotEmpty())<section style="margin-top:0"><h2>Yoxlama gözləyən materiallar</h2>
@include('items.nobody', ['role' => 'estimator'])
@foreach ($waiting as $extra)<div class="task"><div><h3><span class="code">{{ $extra->code() }}</span> {{ $extra->name }}, {{ $extra->unit }}</h3>@include('items.extra')</div>
@if ($open && auth()->user()->approvesExtras())<form method="post" action="{{ route('extras.approve', $extra->id) }}">@csrf<button class="btn wide">Təsdiqlə</button></form>@else<p class="hint">Smeta mühəndisi təsdiq edənə qədər sahəyə verilmir.</p>@endif</div>@endforeach</section>@endif
@if ($toHandOut->isNotEmpty())<section id="verilecek"><h2>Sahəyə verilməlidir</h2>
@include('items.nobody', ['role' => 'storekeeper'])
<p class="hint">Bu materiallar sifarişlər üçün anbarda ayrılıb.@if (count($claims) > $toHandOut->count()) Cəmi {{ count($claims) }} sətir, burada ilk {{ $toHandOut->count() }}.@endif</p>
@foreach ($toHandOut as $line)@php($item = $line->item())<a class="row" href="{{ $open && $item->isApproved() && auth()->user()->keepsStock() ? route('stock.move', [$project->id, $item->ref(), 'ver', 'sifaris' => $line->id]) : route('stock.item', [$project->id, $item->ref()]).'#rezerv' }}"><strong><span class="code">{{ $item->code() }}</span> {{ $item->name }}</strong><span class="hint">{{ $line->request->title() }}, {{ $line->needed_on->format('d.m.Y') }} tarixinə{{ $line->forSite ? ", {$line->forSite->purpose()}" : '' }}</span><b>{{ qty($claims[$line->id]) }} {{ $item->unit }}</b></a>@endforeach</section>@endif
@if (! $stock)<p class="empty">Anbar boşdur. @unless ($project->isClosed())@can('keep-stock')Material gələndə “Material qəbul et” düyməsini basın.@else Material qəbul ediləndə burada görünəcək.@endcan @endunless</p>@else
<form class="filter" method="get" role="search">
  <input name="q" value="{{ $query }}" placeholder="Ad, kod və ya marka" aria-label="Axtarış">
  <select name="bina" aria-label="Bina"><option value="">Bütün binalar</option>@foreach ($sites as $site)<option value="{{ $site->code }}" @selected($site->code === $chosen)>{{ $site->code }} {{ $site->name }}</option>@endforeach</select>
  <button class="btn {{ $open && auth()->user()->keepsStock() ? 'quiet' : '' }}">Axtar</button>@if ($query !== '' || $chosen !== '')<a class="btn quiet" href="{{ route('stock', $project->id) }}">Təmizlə</a>@endif
</form>
@if ($costs)<dl class="sums"><div><dt>Qalığın dəyəri, orta alış qiyməti ilə</dt><dd>@if ($worth === null)<span class="unknown">məlum deyil</span>@else{{ azn($worth) }} AZN @endif</dd></div></dl>
@if ($unknown)<p class="note warning">Natamam hesab: {{ $unknown }} materialın alış qiyməti məlum deyil və cəmə daxil edilməyib.</p>@endif
@if ($partly)<p class="note warning">{{ $partly }} materialın bəzi qəbullarının qiyməti məlum deyil. Dəyəri qiyməti məlum olan qəbulların orta qiyməti ilə hesablanıb.</p>@endif @endif
@if ($items->isEmpty())<p class="empty">Uyğun material tapılmadı.</p>@else
<table class="grid"><thead><tr><th>Kod</th><th>Material</th><th class="n">Anbarda</th><th class="n">Sahədə</th><th class="n">Qalıq</th>@if ($costs)<th class="n">Dəyəri, AZN</th>@endif</tr></thead><tbody>
@foreach ($items as $item)@php($here = $stock[$item->ref()])<tr>
<td class="code"><a class="code" href="{{ route('stock.item', [$project->id, $item->ref()]) }}">{{ $item->code() }}</a></td>
<td class="what">@include('partials.item')@if ($here->onHand('customer')->isPositive())<span class="hint">O cümlədən sifarişçinin materialı: {{ qty($here->onHand('customer')) }} {{ $item->unit }}</span>@endif</td>
<td class="n" data-l="Anbarda"><span>{{ qty($here->at('stock')) }} {{ $item->unit }}@foreach (array_slice($kept[$item->ref()]->figures($project->shares($item)), 1) as $name => $quantity)<br><span class="hint">{{ $name }}: {{ qty($quantity) }}</span>@endforeach</span></td><td class="n" data-l="Sahədə">{{ qty($here->at('site')) }} {{ $item->unit }}</td><td class="n" data-l="Qalıq"><strong>{{ qty($here->onHand()) }} {{ $item->unit }}</strong></td>
@if ($costs)@php($value = $here->value())<td class="n" data-l="Dəyəri, AZN">@if ($value === null)<span class="unknown">məlum deyil</span>@else{{ azn($value) }}@endif</td>@endif
</tr>@endforeach</tbody></table>
@include('partials.pages', ['list' => $items, 'back' => 'Əvvəlki səhifə', 'next' => 'Növbəti səhifə'])@endif @endif
@if ($receipts->isNotEmpty())<section id="qebullar"><h2>Qəbullar</h2>
@foreach ($receipts as $receipt)<a class="row" href="{{ route('receipts.show', $receipt->id) }}"><strong>{{ $receipt->title() }}</strong><span class="hint">{{ $receipt->sourceText() }}, {{ $receipt->received_on->format('d.m.Y') }}, {{ $receipt->materials }} material</span>@unless ($receipt->posted_at)<span class="tag preparing">Qaralama</span>@endunless</a>@endforeach
@include('partials.pages', ['list' => $receipts])</section>@endif
@endsection
