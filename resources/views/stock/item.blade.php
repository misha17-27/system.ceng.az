@extends('layout')
@section('title', $item->name)
@section('content')
@php($costs = auth()->user()->seesCosts())
@php($keeps = auth()->user()->keepsStock() && ! $project->isClosed())
<p class="crumb"><a href="{{ route('stock', $project->id) }}">{{ $project->title() }}, anbar</a></p>
<h1>{{ $item->name }}</h1><p class="hint"><span class="code">{{ $item->code() }}</span> {{ $item->chosenHint() }}</p>
@if ($item instanceof App\Models\ExtraMaterial)@include('items.extra', ['extra' => $item])@endif
@unless ($item->isApproved())<p class="note warning">Bu material smetada yoxdur. Smeta mühəndisi təsdiq edənə qədər sahəyə verilmir.</p>
@include('items.nobody', ['role' => 'estimator'])
@if (! $project->isClosed() && auth()->user()->approvesExtras())<form method="post" action="{{ route('extras.approve', $item->id) }}">@csrf<button class="btn">Təsdiqlə</button></form>@endif @endunless
<dl class="sums"><div><dt>Anbarda</dt><dd>{{ qty($stock->at('stock')) }} {{ $item->unit }}</dd></div>@if ($isShared || $claims)<div><dt>{{ $isShared ? 'Binalara ayrılıb' : 'Sifarişlər üçün ayrılıb' }}</dt><dd>{{ qty($kept->total()) }} {{ $item->unit }}</dd></div><div><dt>Sərbəst</dt><dd>{{ qty($kept->free()) }} {{ $item->unit }}</dd></div>@endif<div><dt>Sahədə</dt><dd>{{ qty($stock->at('site')) }} {{ $item->unit }}</dd></div>
@foreach (['Köçürmə ilə gəlib' => $moved[0], 'Köçürmə ilə verilib' => $moved[1]] as $name => $some)@if ($some->isPositive())<div><dt>{{ $name }}</dt><dd>{{ qty($some) }} {{ $item->unit }}</dd></div>@endif @endforeach
@if ($costs)@php($value = $stock->value())<div><dt>Qalığın dəyəri</dt><dd>@if ($value === null)<span class="unknown">məlum deyil</span>@else{{ azn($value) }} AZN @endif</dd></div>
@foreach (['Alınıb' => $stock->boughtValue(), 'İstifadə olunub' => $stock->usedValue()] as $name => $sum)<div><dt>{{ $name }}</dt><dd>@if ($sum === null)<span class="unknown">məlum deyil</span>@else{{ azn($sum) }} AZN @endif</dd></div>@endforeach
<div><dt>Orta alış qiyməti</dt><dd>@if ($stock->averagePrice() === null)<span class="unknown">məlum deyil</span>@else{{ azn($stock->averagePrice()) }} AZN @endif</dd></div>
@if ($item instanceof App\Models\EstimateLine)<div><dt>Planda alış qiyməti</dt><dd>@if ($item->purchase_price === null)<span class="unknown">məlum deyil</span>@else{{ price($item->purchase_price) }} AZN @endif</dd></div>@endif @endif</dl>
@if ($stock->onHand('customer')->isPositive())<p class="hint">Sifarişçinin materialı: anbarda {{ qty($stock->at('stock', 'customer')) }}, sahədə {{ qty($stock->at('site', 'customer')) }} {{ $item->unit }}.{{ $costs ? ' Dəyərə daxil deyil.' : '' }}</p>@endif
@if ($costs && $stock->hasUnpriced() && $stock->averagePrice())<p class="note warning">Bəzi qəbulların qiyməti məlum deyil. Orta qiymət yalnız qiyməti məlum olanlardan hesablanıb.</p>@endif
@foreach ($offered as $transfer)<p class="note"><a href="{{ route('transfers.show', $transfer->id) }}">{{ $transfer->amount() }} {{ $transfer->goal() }} üçün təsdiq gözləyir</a></p>@endforeach
@if ($actions || $gives)<div class="actions">@foreach ($actions as $slug => $action)<a class="btn {{ $loop->first && $item->isApproved() ? '' : 'quiet' }}" href="{{ route('stock.move', [$project->id, $item->ref(), $slug]) }}">{{ $action[1] }}</a>@endforeach
@if ($gives)<a class="btn quiet" href="{{ route('transfers.create', [$project->id, $item->ref()]) }}">Başqa binaya ver</a>@endif</div>@endif
@include('stock.kept')
<section><h2>Ehtiyac</h2>@include('items.need', ['unit' => $item->unit])@include('approvals.state')</section>
@include('changes.way', ['text' => 'Bu material müqavilədə yoxdur: sifarişçi onun üçün pul ödəməyə hələ razılıq verməyib. Dəyişiklik sorğusu açın.'])
<section id="hereketler"><h2>Hərəkətlər</h2>
@if ($movements->isEmpty())<p class="empty">Bu material hələ anbara gəlməyib.</p>@else
<table class="grid"><thead><tr><th>Tarix</th><th>Əməliyyat</th><th class="n">Miqdar</th><th>Kim</th>@if ($keeps)<th></th>@endif</tr></thead><tbody>
@foreach ($movements as $movement)<tr>
<td>{{ $movement->happened_on->format('d.m.Y') }}</td>
<td class="what"><strong>@if ($movement->reverses_id)Geri alındı: @endif {{ $movement->title() }}</strong><span class="hint">{{ $movement->isDirectUse() ? ($movement->forSite ?? $item->site)->name : collect([$movement::PLACES[$movement->from_place] ?? null, $movement::PLACES[$movement->to_place] ?? null])->filter()->implode(' → ') }}{{ $movement->owner === 'customer' ? ', sifarişçinin materialı' : '' }}{{ $movement->forSite && ! $movement->isDirectUse() ? ", {$movement->forSite->name}" : '' }}</span>
@if ($movement->reason)<span class="hint">Səbəb: {{ $movement->reason }}</span>@endif @if ($movement->receiptLine)<a href="{{ route('receipts.show', $movement->receiptLine->receipt_id) }}">Qəbula bax</a>@endif @if ($movement->reportMaterial)@can('see-reports')<a href="{{ route('reports.show', $movement->reportMaterial->report_id) }}">Hesabata bax</a>@endcan @endif
@if ($movement->transfer)<a href="{{ route('transfers.show', $movement->transfer_id) }}">{{ $movement->transfer->site_id === $movement->transfer->to_site_id ? 'Köçürməyə bax' : "{$movement->transfer->site->name} → {$movement->transfer->toSite->name}" }}</a>@endif</td>
<td class="n" data-l="Miqdar">{{ $movement->from_place === null ? '+' : ($movement->to_place === null ? '−' : '') }}{{ qty($movement->quantity) }} {{ $item->unit }}</td>
<td class="what">@if ($movement->given_by)<span class="hint">Verdi: {{ $movement->given_by }}</span>@endif @if ($movement->taken_by)<span class="hint">Aldı: {{ $movement->taken_by }}</span>@endif<span class="hint">Yazdı: {{ $movement->user->full_name }}</span></td>
@if ($keeps)<td>@if ($movement->reversal)<span class="tag loss">Geri alınıb</span>@elseif (! $movement->reverses_id && ! in_array($movement->kind, ['use', 'transfer'], true) && ! ($movement->kind === 'receipt' && $movement->receiptLine?->uses_of_receipt_exists))@include('partials.danger', ['bag' => "back{$movement->id}", 'action' => route('stock.reverse', $movement->id), 'text' => 'Geri al', 'question' => 'Səhvdirsə, əks əməliyyat yaradılacaq. Köhnə qeyd qalır.', 'yes' => 'Bəli, geri al'])@endif</td>@endif
</tr>@endforeach</tbody></table>@endif
@include('partials.pages', ['list' => $movements])</section>
@endsection
