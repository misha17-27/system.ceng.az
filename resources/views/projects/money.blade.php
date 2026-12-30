@php($costs = auth()->user()->seesCosts())
<dl class="sums"><div><dt>Alınıb, invoyslar üzrə</dt><dd>{{ azn($money->invoiced) }} AZN</dd></div>
@if ($costs)<div><dt>Faktiki maya dəyəri</dt><dd>@if ($money->cost() === null)<span class="unknown">məlum deyil</span>@else{{ azn($money->cost()) }} AZN @if ($money->usedUnknown())<span class="partial">natamam</span>@endif @endif</dd></div>@endif
<div><dt>Ödənilib</dt><dd>{{ azn($money->paid) }} AZN</dd></div><div><dt>Borc</dt><dd>{{ azn($money->debt) }} AZN</dd></div>
@if ($money->advance->isPositive())<div><dt>Təchizatçılarda avans</dt><dd>{{ azn($money->advance) }} AZN</dd></div>@endif
@if ($costs)<div><dt>Qalan materialın dəyəri</dt><dd>@if ($money->stockValue() === null)<span class="unknown">məlum deyil</span>@else{{ azn($money->stockValue()) }} AZN @if ($money->stockUnknown())<span class="partial">natamam</span>@endif @endif</dd></div>@endif</dl>
@if ($costs)<p class="hint">Faktiki maya dəyəri: işlədilən material {{ $money->used() === null ? 'məlum deyil' : azn($money->used()).' AZN' }}, əlavə xərclər {{ azn($money->expenses) }} AZN. Bu məbləğlər fərqli şeyləri göstərir və bir-biri ilə toplanmır.</p>
@if ($money->usedUnknown() || $money->stockUnknown())<p class="note warning">Natamam hesab: bəzi qəbulların alış qiyməti məlum deyil. İnvoys yazılanda qiymət özü görünəcək.</p>@endif @endif
