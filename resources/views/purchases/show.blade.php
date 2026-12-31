@extends('layout')
@section('title', $order->title())
@section('content')
@php($priced = auth()->user()->seesOrderPrices())
@php($open = ! $order->project->isClosed())
<p class="crumb"><a href="{{ route('purchases') }}">Satınalma</a></p>
<div class="head"><div><h1>{{ $order->title() }}</h1><p class="hint"><a href="{{ route('suppliers.show', $order->supplier_id) }}">{{ $order->supplier->name }}</a>, {{ $order->project->title() }}. Sifariş verdi: {{ $order->user->full_name }}@if ($order->ordered_at), {{ $order->ordered_at->format('d.m.Y') }}@endif</p></div>@include('partials.status', ['status' => $order->status, 'names' => $order::STATUSES])</div>
@if ($order->cancel_reason)<p class="note warning">Ləğv edilib. Səbəb: {{ $order->cancel_reason }}</p>@endif
@if ($warning)<p class="note warning">{{ Str::ucfirst($warning->risk) }}.</p>@endif
@if ($surplus)<p class="note warning">{{ $surplus }}</p>@endif
<dl class="sums">@if ($order->expected_on)<div><dt>Nə vaxt gələcək</dt><dd>{{ $order->expected_on->format('d.m.Y') }}</dd></div>@endif
@if ($priced)<div><dt>Çatdırılma</dt><dd>@if ($order->delivery_cost === null)<span class="unknown">yazılmayıb</span>@else{{ azn($order->delivery_cost) }} AZN @endif</dd></div><div><dt>Cəmi</dt><dd>@if ($order->total() === null)<span class="unknown">məlum deyil</span>@else{{ azn($order->total()) }} AZN @if ($order->hasUnknownPrice())<span class="partial">natamam: bəzi qiymətlər məlum deyil</span>@endif @endif</dd></div>@endif
@if ($priced && $rest = $order->rest($received))<div><dt>Hələ gəlməyib</dt><dd>@if ($rest[0] === null)<span class="unknown">məlum deyil</span>@else{{ azn($rest[0]) }} AZN @if ($rest[1])<span class="partial">natamam: bəzi qiymətlər məlum deyil</span>@endif @endif</dd></div>@endif</dl>
@if ($priced && $order->terms)<p>Ödəniş şərtləri: {{ $order->terms }}</p>@endif
<table class="grid"><thead><tr><th>Kod</th><th>Material</th><th class="n">Sifariş</th><th class="n">Gəlib</th><th class="n">Açıq qalıb</th>@if ($priced)<th class="n">Qiymət</th><th class="n">Məbləğ</th>@endif</tr></thead><tbody>
@foreach ($order->lines as $line)@php($item = $line->requestLine->item())@php($came = $received[$line->id] ?? Brick\Math\BigDecimal::zero())@php($left = $line->left($received))<tr>
<td class="code">{{ $item->code() }}</td>
<td class="what">@include('partials.item')<span class="hint">Material sifarişi № {{ $line->requestLine->request->number }}</span>@if ($line->excess_reason)<span class="hint">Artıq almağın səbəbi: {{ $line->excess_reason }}</span>@endif
@if ($line->approval)@php($now = $clearance?->inForce($item))<span class="hint">Sifarişçi təsdiqləyib: @if ($line->approval->isOpenTo(auth()->user()))<a href="{{ route('approvals.show', $line->approval_id) }}">{{ $line->approval->name() }}</a>@else{{ $line->approval->name() }}@endif</span>
@if ($clearance && $now?->id !== $line->approval_id)<span class="wrong">{{ match (true) { (bool) $now => "Sonra sifarişçi başqa versiyanı təsdiqləyib: {$now->name()}.", $line->approval->status === 'cancelled' => 'Bu təsdiq sonra ləğv edilib.', default => 'Bu təsdiq daha qüvvədə deyil.' } }}</span>@endif @endif</td>
<td class="n" data-l="Sifariş">{{ qty($line->quantity) }} {{ $item->unit }}</td>
<td class="n" data-l="Gəlib">{{ qty($came) }} {{ $item->unit }}</td>
<td class="n" data-l="Açıq qalıb"><span>{{ $order->status === 'cancelled' ? '0' : qty($left) }} {{ $item->unit }}@if ($priced && $order->isOpen() && $left->isPositive() && $line->price !== null)<br><span class="hint">{{ azn($line->total($left)) }} AZN</span>@endif</span></td>
@if ($priced)<td class="n" data-l="Qiymət">@if ($line->price === null)<span class="unknown">məlum deyil</span>@else{{ price($line->price) }}@endif</td><td class="n" data-l="Məbləğ">@if ($line->price === null)<span class="unknown">məlum deyil</span>@else{{ azn($line->total()) }}@endif</td>@endif
</tr>@endforeach</tbody></table>
@if ($open && $order->isOpen())@cannot('keep-stock')<p class="hint">Gələn materialı anbardar qəbul edir.{{ $order->project->hasPerson(App\Support\Role::Storekeeper) ? '' : ' Layihədə anbardar yoxdur: şirkət rəhbəri və ya administrator “Əməkdaşlar” bölməsində bu rolu verir.' }}</p>@endcannot
@can('edit-purchases')<form class="narrow left" style="margin:20px 0" method="post" action="{{ route('orders.expect', $order->id) }}">@csrf @include('partials.mark')
@include('partials.input', ['name' => 'expected_on', 'label' => $order->expected_on ? 'Təchizatçı başqa tarix deyib?' : 'Nə vaxt gələcək?', 'type' => 'date', 'value' => $order->expected_on?->format('Y-m-d'), 'extra' => ['min' => today()->format('Y-m-d')]])
<button class="btn quiet">Yeni tarixi saxla</button></form>@endcan
<div class="actions" style="margin-top:20px">
@can('keep-stock')<a class="btn" href="{{ route('receipts.create', [$order->project_id, 'sifaris' => $order->id]) }}">Material gəlib, qəbul et</a>@endcan
@can('edit-purchases')@include('partials.danger', ['bag' => 'cancel', 'action' => route('orders.cancel', $order->id), 'text' => 'Sifarişi ləğv et', 'question' => 'Hələ gəlməyən material artıq gözlənilməyəcək. Qəbul edilənlər anbarda qalır.', 'yes' => 'Bəli, ləğv et'])@endcan</div>@endif
@if ($receipts->isNotEmpty())<section><h2>Qəbullar</h2>@foreach ($receipts as $receipt)<a class="row" href="{{ route('receipts.show', $receipt->id) }}"><strong>{{ $receipt->title() }}</strong><span class="hint">{{ $receipt->received_on->format('d.m.Y') }}</span></a>@endforeach</section>@endif
@endsection
