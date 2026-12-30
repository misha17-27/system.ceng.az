{{-- What it changes in the estimates, row by row. Whoever sees no sale prices reads the volumes alone. --}}
@if ($rows->isNotEmpty())@php($sale = auth()->user()->seesSale())<section id="movqeler"><h2>Smetada dəyişənlər</h2>
<table class="grid"><thead><tr><th>Kod</th><th>Ad</th><th class="n">Həcmin fərqi</th>@if ($sale)<th class="n">Satış</th><th class="n">Məbləğin fərqi</th>@endif</tr></thead><tbody>
@foreach ($rows as $row)@php([$volume, $sum] = [Brick\Math\BigDecimal::of($row->quantity), $row->saleTotal()])<tr><td class="code">{{ $row->code() }}</td><td class="what"><strong>{{ $row->about()->name }}</strong><span class="hint">{{ collect([$row::KINDS[$row->what], $row->about()->spec, $row->fromLine ? "{$row->fromLine->code()} mövqeyinin davamı" : null])->filter()->implode(', ') }}</span></td>
<td class="n" data-l="Həcmin fərqi">@if ($row->what === 'price')dəyişmir: {{ qty($volume) }} {{ $row->unit }}@else{{ $volume->isPositive() ? '+' : '' }}{{ qty($volume) }} {{ $row->unit }}@endif</td>
@if ($sale)<td class="n" data-l="Satış">@if ($row->sale_price === null)<span class="unknown">məlum deyil</span>@else{{ $row->what === 'price' && $row->was_price !== null ? price($row->was_price).' → ' : '' }}{{ price($row->sale_price) }}@endif</td>
<td class="n" data-l="Məbləğin fərqi">@if ($sum === null)<span class="unknown">məlum deyil</span>@else{{ $sum->isPositive() ? '+' : '' }}{{ azn($sum) }}@endif</td>@endif</tr>@endforeach</tbody></table>
@include('partials.pages', ['list' => $rows, 'back' => 'Əvvəlki səhifə', 'next' => 'Növbəti səhifə'])</section>@endif
