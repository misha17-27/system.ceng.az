{{-- The contract changes by another sum than the rows add up to, with the reason. "$opens" are the words on the button. A request in which nothing is written yet has no part about the sum, so this is the place that a mistake leads to. --}}
@php([$bag, $rowsSum, $isWhole] = [$errors->getBag('mebleg'), $sums::rows($sums->rows), $sums->rows->isNotEmpty() && $sums->unpriced() === 0])
@php($typed = $bag->any() || old('way') !== null)
@php($sum = $change->amount === null ? null : Brick\Math\BigDecimal::of($change->amount))
@php($way = $typed ? old('way') : ($sum === null ? ($isWhole ? 'rows' : null) : ($sum->isZero() ? 'same' : ($sum->isPositive() ? 'more' : 'less'))))
@includeWhen($sums->isEmpty(), 'partials.said', ['at' => 'mebleg'])
<details class="more wideopen" @if ($sums->isEmpty()) id="mebleg" @endif @if ($typed) open @endif><summary class="btn quiet">{{ $opens }}</summary>
<form class="narrow left" method="post" action="{{ route('changes.amount', $change->id) }}">@csrf @include('partials.mark', ['version' => $sums->mark(), 'within' => 'mebleg'])
@if ($bag->has('moved'))<p class="note error" role="alert">{{ $bag->first('moved') }}</p>@endif
<fieldset class="field @if ($bag->has('way')) bad @endif"><legend>Müqavilənin məbləği necə dəyişir?</legend>
@foreach (($isWhole ? ['rows' => 'Mövqelərin cəmi qədər: '.($rowsSum->isPositive() ? '+' : '').azn($rowsSum).' AZN'] : []) + ['more' => 'Artır', 'less' => 'Azalır'] + ($sums->rows->isEmpty() && $sum === null ? [] : ['same' => 'Dəyişmir']) as $key => $word)<label class="check"><input type="radio" name="way" value="{{ $key }}" required @checked($way === $key)> {{ $word }}</label>@endforeach
@if ($bag->has('way'))<p class="wrong" role="alert">{{ $bag->first('way') }}</p>@endif</fieldset>
<div class="field @if ($bag->has('amount')) bad @endif"><label for="amount">Nə qədər, AZN?</label><input id="amount" name="amount" value="{{ $typed ? old('amount') : ($sum === null || $sum->isZero() ? '' : box($sum->abs())) }}" inputmode="decimal" autocomplete="off">
<div class="hint">Yalnız fərqi yazın, {{ $contract->vat }}.</div>@if ($bag->has('amount'))<p class="wrong" role="alert">{{ $bag->first('amount') }}</p>@endif</div>
<div class="field @if ($bag->has('amount_reason')) bad @endif"><label for="amount_reason">Səbəb</label><input id="amount_reason" name="amount_reason" value="{{ $typed ? old('amount_reason') : $change->amount_reason }}" maxlength="300">
<div class="hint">{{ $sums->rows->isEmpty() ? 'Məbləğ niyə dəyişir? Məsələn: endirim.' : 'Məbləğ niyə mövqelərin cəmindən fərqlidir? Məsələn: endirim, ƏDV, smetada səhv.' }} Bunu sifarişçi də oxuyacaq.</div>@if ($bag->has('amount_reason'))<p class="wrong" role="alert">{{ $bag->first('amount_reason') }}</p>@endif</div>
<button class="btn quiet">Məbləği saxla</button></form></details>
