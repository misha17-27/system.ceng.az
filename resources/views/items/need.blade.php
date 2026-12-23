@php($buy = $need->toBuy())
<dl class="sums small">
@if ($need->plan)<div><dt>Smeta üzrə</dt><dd>{{ qty($need->plan) }} {{ $unit }}</dd></div>@endif
<div><dt>İstifadə olunub</dt><dd>{{ qty($need->used) }} {{ $unit }}</dd></div>
<div><dt>Mövcuddur</dt><dd>{{ qty($need->onHand) }} {{ $unit }}</dd></div>
<div><dt>Yoldadır</dt><dd>{{ qty($need->onWay) }} {{ $unit }}</dd></div>
<div><dt>Artıq sifarişlərdə</dt><dd>{{ qty($need->requested) }} {{ $unit }}</dd></div>
@if ($buy)<div><dt>{{ $buy->isNegative() ? 'Artıqdır' : 'Alınmalıdır' }}</dt><dd>{{ qty($buy->abs()) }} {{ $unit }}</dd></div>@endif
</dl>
