{{-- Why a sum is not all of it, see ProjectMoney::reasons(). Every name leads to where it is put right, if the reader may go there. --}}
<div class="note warning" style="margin-bottom:16px">Natamam hesab, çünki:<ul>
@foreach ($reasons as $why)@php($end = $why->then === '' ? '' : '.')<li>{{ $why->text }}{{ $why->names ? ': ' : $end }}@foreach ($why->names as [$name, $url])@if ($url)<a href="{{ $url }}">{{ $name }}</a>@else{{ $name }}@endif{{ $loop->last ? ($why->more ? ' və ' : $end) : '; ' }}@endforeach @if ($why->more && $why->all)<a href="{{ $why->all }}">daha {{ $why->more }}</a>{{ $end }}@elseif ($why->more)daha {{ $why->more }}{{ $end }}@endif @if ($why->do)<a href="{{ $why->do[0] }}">{{ $why->do[1] }}</a>{{ $why->do[2] }}@else{{ $why->then }}@endif</li>
@endforeach</ul></div>
