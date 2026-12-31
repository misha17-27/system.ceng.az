{{-- Below the sum of the contract: what waits to be agreed to, and what was done without anybody's consent. Neither is in that sum or in the percent. Until there is a contract, nobody has agreed to anything. --}}
@php([$waiting, $over] = [$panel->changes(), $panel->money()->settled()->now === null ? null : $panel->progress()])
@php($asked = $waiting ? $waiting->decided + $waiting->asked : 0)
@php($parts = array_filter([
    $asked && ! $waiting->sum->isZero() ? 'təsdiqlənsə '.($waiting->sum->isPositive() ? '+' : '').azn($waiting->sum) : null,
    $asked && $waiting->days ? App\Models\Change::inDays($waiting->days) : null,
    $asked && $waiting->sum->isZero() && ! $waiting->days ? "qərar gözləyir: {$asked}" : null,
    $waiting?->counting ? "hesablanır: {$waiting->counting}" : null,
]))
@if ($parts || $over?->exceeded)<span class="hint"><a href="{{ route('changes', $panel->project->id) }}">@foreach ($parts as $part)<span>{{ $part }}</span>@endforeach
@if ($over?->exceeded)<span class="loss">razılaşdırılmamış iş: {{ $over->exceeded > $over->unpriced ? azn($over->beyond) : 'qiymət yoxdur' }}</span>@if ($over->unpriced && $over->exceeded > $over->unpriced)<span class="partial">natamam</span>@endif @endif</a></span>@endif
