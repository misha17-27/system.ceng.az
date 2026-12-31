{{-- What waits to be agreed to, and what was done without anybody's consent. Neither is in the contract or in the percent. "waiting" is Changes::waiting() of this project. Until there is a contract, nobody has agreed to anything. --}}
@php([$asked, $over] = [$waiting ? $waiting->decided + $waiting->asked : 0, $panel->project->contract ? $panel->progress() : null])
@php($parts = array_filter([
    $asked && ! $waiting->sum->isZero() ? ($waiting->sum->isPositive() ? '+' : '').azn($waiting->sum) : null,
    $asked && $waiting->days ? App\Models\Change::inDays($waiting->days) : null,
    $asked && $waiting->sum->isZero() && ! $waiting->days ? "qərar gözləyir: {$asked}" : null,
    $waiting?->counting ? "hesablanır: {$waiting->counting}" : null,
]))
@foreach ($parts as $part)<span>{{ $part }}</span>@endforeach
@if ($over?->exceeded)<span class="loss">razılaşdırılmamış<br>iş: {{ $over->exceeded > $over->unpriced ? azn($over->beyond) : 'qiymət yoxdur' }}</span>@if ($over->unpriced && $over->exceeded > $over->unpriced)<span class="partial">natamam</span>@endif
@elseif (! $parts){{ 'yoxdur' }}@endif
