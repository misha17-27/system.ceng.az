{{-- Why a sum is not all of it, see ProjectMoney::reasons(). Every name leads to where it is put right. --}}
<div class="note warning" style="margin-bottom:16px">Natamam hesab, çünki:<ul>
@foreach ($reasons as $why)<li>{{ $why->text }}@if ($why->names): @foreach ($why->names as [$name, $url])<a href="{{ $url }}">{{ $name }}</a>{{ $loop->last ? '' : '; ' }}@endforeach @if ($why->more) və <a href="{{ $why->all }}">daha {{ $why->more }}</a>@endif @endif{{ $why->then === '' ? '' : '.' }} @if ($why->do)<a href="{{ $why->do[0] }}">{{ $why->do[1] }}</a>{{ $why->do[2] }}@else{{ $why->then }}@endif</li>
@endforeach</ul></div>
