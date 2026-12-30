{{-- What may be given, and what the building that gives it still needs itself. --}}
<div><dt>Vermək olar</dt><dd>@foreach ($most as $owner => $some){{ $owner === 'customer' ? 'sifarişçinin ' : (count($most) > 1 ? 'şirkətin ' : '') }}{{ qty($some) }} {{ $item->unit }}{{ $loop->last ? '' : ', ' }}@endforeach
@if ($project->shares($item))@if ($kept->total()->isPositive())<span class="hint consent">{{ $kept->told($project) }} <a href="{{ route('stock.item', [$project->id, $item->ref()]) }}#rezerv">Rezervə bax</a></span>@endif
@elseif ($kept->claimed()->isPositive())<span class="hint consent">Bunun {{ qty($kept->claimed()) }} {{ $item->unit }} miqdarı sifarişlər üçün ayrılıb. Onu da versəniz, yenidən alınmalı olacaq.</span>@endif</dd></div>
@if ($left !== null)<div><dt>Smeta üzrə {{ $item->site->isGeneral() ? 'ümumi hissə' : $item->site->name }} üçün hələ lazımdır</dt><dd>{{ qty($left) }} {{ $item->unit }}</dd></div>@endif
