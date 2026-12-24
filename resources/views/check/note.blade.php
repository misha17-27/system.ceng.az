{{-- On the offer: what the drawings have raised and nobody has answered yet. It warns, but does not stop anybody. --}}
@php([$open, $unread] = [$check->open(), $check->unread()])
@if ($open->isNotEmpty() || $unread->isNotEmpty())<div class="note warning">@if ($open->isNotEmpty())<strong>Cizgi ilə yoxlamada {{ $open->count() }} açıq sual var.</strong>
@can('see-costs')@php([$sum, $unknown] = $check->risk()) Ehtimal olunan xərc: {{ azn($sum) }} AZN{{ $unknown ? ", {$unknown} sualın xərci məlum deyil" : '' }}.@endcan
<ul>@foreach ($open->take(3) as $gap)<li>{{ $gap->title() }}: {{ $gap->summary() }}</li>@endforeach @if ($open->count() > 3)<li>və daha {{ $open->count() - 3 }}</li>@endif</ul>@endif
@if ($unread->isNotEmpty())<p style="margin:6px 0 0">Tam yoxlanılmayan sənəd: {{ $unread->count() }}.</p>@endif<p style="margin:6px 0 0"><a href="{{ route('check', $project->id) }}">Yoxlamanı aç</a></p></div>@endif
