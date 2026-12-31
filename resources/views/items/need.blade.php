@php($buy = $need->toBuy())
<dl class="sums small">
@if ($atFirst)<div><dt>İlkin smetada</dt><dd>{{ $atFirst }}</dd></div>@endif
@if ($need->plan)<div><dt>Smeta üzrə</dt><dd>{{ qty($need->plan) }} {{ $unit }}</dd></div>@endif
@if ($need->beyond)<div><dt>{{ $need->plan ? 'Cizgi üzrə əlavə' : 'Cizgi üzrə' }}</dt><dd>{{ qty($need->beyond) }} {{ $unit }}</dd></div>@endif
<div><dt>İstifadə olunub</dt><dd>{{ qty($need->used) }} {{ $unit }}</dd></div>
{{-- Of what stands under other codes it is not known how much is used up already. --}}
@if ($need->left() && $need->elsewhere()->isZero())<div><dt>Qalan ehtiyac</dt><dd>{{ qty($need->left()) }} {{ $unit }}</dd></div>@endif
<div><dt>Mövcuddur</dt><dd>{{ qty($need->onHand) }} {{ $unit }}</dd></div>
<div><dt>Yoldadır</dt><dd>{{ qty($need->onWay) }} {{ $unit }}</dd></div>
<div><dt>Artıq sifarişlərdə</dt><dd>{{ qty($need->asked()) }} {{ $unit }}</dd></div>
@if ($need->elsewhere()->isPositive())<div><dt>Başqa kodla sifariş olunub və ya alınıb</dt><dd>{{ qty($need->elsewhere()) }} {{ $unit }}</dd></div>@endif
@if ($buy)<div><dt>{{ $buy->isNegative() ? 'Artıqdır' : 'Alınmalıdır' }}</dt><dd>{{ qty($buy->abs()) }} {{ $unit }}</dd></div>@endif
</dl>
{{-- From whom it comes is for those who deal with suppliers, when it comes is for everybody. --}}
@if ($need->orders)<p class="hint">Yolda olan nə vaxt gələcək:
@foreach (array_slice($need->orders, 0, 3) as $order)@php($told = ($order->expected_on ? date('d.m.Y', strtotime($order->expected_on)) : 'Günü yazılmayıb').': '.qty($order->left)." {$unit}")<br>
@can('see-purchases')<a href="{{ route('orders.show', $order->order_id) }}">{{ $told }}, {{ $order->supplier }}</a>@else{{ $told }}@endcan
@if ($order->expected_on && $order->expected_on < today()->format('Y-m-d'))<span class="loss">, gecikir</span>@endif @endforeach
@if (count($need->orders) > 3)<br>və daha {{ count($need->orders) - 3 }} sifariş @endif</p>@endif
