{{-- What becomes of the contract: as it is now, and as it will be. Later on only what this request has changed: others may have come into force since. --}}
@php($user = auth()->user())
@php($more = fn ($number, string $text) => ($number->isPositive() ? '+' : '').$text)
@if (! $sums->isEmpty())<section id="mebleg"><h2>Müqavilədə dəyişənlər</h2>
@include('partials.said', ['at' => 'mebleg'])
@php([$amount, $unknown] = [$sums->amount(), $change->amount === null && $sums->unpriced() > 0])
<table class="grid"><thead><tr><th>Müqavilə</th>@if ($change->isOpen())<th class="n">İndi</th><th class="n">Olacaq</th>@endif<th class="n">Fərq</th></tr></thead><tbody>
@if ($user->seesSale())<tr><td class="what"><strong>Məbləğ</strong><span class="hint">{{ $contract->vat }}</span></td>
@if ($change->isOpen())<td class="n" data-l="İndi">{{ azn($contract->sum()) }} AZN</td><td class="n" data-l="Olacaq">@if ($unknown)<span class="unknown">məlum deyil</span>@else<strong>{{ azn($contract->sum()->plus($amount)) }} AZN</strong>@endif</td>@endif
<td class="n" data-l="Fərq">@if ($unknown)<span class="unknown">natamam</span>@else{{ $more($amount, azn($amount)) }} AZN @endif</td></tr>@endif
<tr><td class="what"><strong>Son gün</strong></td>@if ($change->isOpen())<td class="n" data-l="İndi">{{ $contract->endsOn()->format('d.m.Y') }}</td><td class="n" data-l="Olacaq"><strong>{{ $contract->endsOn(more: $change->days)->format('d.m.Y') }}</strong></td>@endif<td class="n" data-l="Fərq">{{ $change->days ? $change::inDays($change->days) : 'dəyişmir' }}</td></tr>
@if ($user->seesCosts())@php([$cost, $uncosted] = $sums->costs())<tr><td class="what"><strong>Plan maya dəyəri</strong>@if ($uncosted)<span class="hint">Natamam: {{ $uncosted }} mövqenin alış və ya işçilik qiyməti məlum deyil</span>@endif</td>@if ($change->isOpen())@php($now = App\Support\Estimate\Totals::of($project)->cost)<td class="n" data-l="İndi">{{ azn($now) }} AZN</td><td class="n" data-l="Olacaq"><strong>{{ azn($now->plus($cost)) }} AZN</strong></td>@endif<td class="n" data-l="Fərq">{{ $more($cost, azn($cost)) }} AZN</td></tr>@endif</tbody></table>
@if ($user->seesSale() && $change->isOpen() && $change->amount === null && ($other = $sums->otherVat())->isNotEmpty())<p class="note warning">Müqavilənin məbləği {{ $contract->vat }}, {{ $other->map(fn ($estimate) => "{$estimate->number} smetasının qiymətləri isə {$estimate->vat}")->implode(', ') }} yazılıb. Mövqelərin cəmi müqavilənin fərqi olmaya bilər: məbləği yoxlayın və lazımdırsa, ayrıca yazın.</p>@endif
@if ($user->seesSale() && $change->amount_reason)<p class="hint">@if ($sums->rows->isNotEmpty())Mövqelərin cəmi {{ $more($sums::rows($sums->rows), azn($sums::rows($sums->rows))) }} AZN-dir{{ $sums->unpriced() ? ", amma {$sums->unpriced()} mövqenin satış qiyməti məlum deyil" : '' }}. @endif Fərqin səbəbi: {{ $change->amount_reason }}</p>@endif
@if ($change->days_reason)<p class="hint">Müddət niyə dəyişir: {{ $change->days_reason }}</p>@endif
@includeWhen($turn->may('amount'), 'changes.amount', ['opens' => 'Məbləği dəyiş'])</section>@endif
