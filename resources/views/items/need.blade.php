@php($buy = $need->toBuy())
<dl class="sums small">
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
