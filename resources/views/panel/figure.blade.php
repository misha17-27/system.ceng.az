@php($value = $panel->figure($what))
@if ($value === null)<span class="unknown">{{ $what === 'icra' ? 'hesablanmır' : 'məlum deyil' }}</span>
@elseif ($what === 'icra'){{ qty($value) }}%
@elseif ($what === 'gecikme')<span class="{{ $value ? 'loss' : '' }}">{{ $value }}</span>
@else{{ azn($value) }}@if ($what === 'maya' && $panel->money()->usedUnknown()) <span class="partial">natamam</span>@endif
@endif
