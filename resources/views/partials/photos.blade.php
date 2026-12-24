{{-- Photos of a report or of a visit. $remove gives the address that takes one of them away. --}}
@include('partials.said', ['at' => 'fotolar'])
@if ($photos->isNotEmpty())<ul class="album">@foreach ($photos as $photo)<li><a href="{{ route('files.show', $photo->id) }}" target="_blank" rel="noopener"><img src="{{ route('files.show', $photo->id) }}" alt="Foto {{ $loop->iteration }}: {{ $photo->original_name }}" loading="lazy"></a>
@if ($edits)<form method="post" action="{{ $remove($photo) }}">@csrf @method('delete')<button class="btn quiet" aria-label="Foto {{ $loop->iteration }}: sil">Sil</button></form>@endif</li>@endforeach</ul>@endif
@if ($edits && $photos->count() < $most)@php($wrong = collect($errors->getBag('fotolar')->all())->unique())
<form class="narrow left" method="post" action="{{ $add }}" enctype="multipart/form-data">@csrf
<div class="field @if ($wrong->isNotEmpty()) bad @endif"><label for="photos">Foto seçin</label><input id="photos" type="file" name="photos[]" multiple required accept="image/jpeg,image/png"><div class="hint">Bir neçə foto seçmək olar, cəmi ən çox {{ $most }}. İndi: {{ $photos->count() }}.</div>
@foreach ($wrong as $message)<p class="wrong" role="alert">{{ $message }}</p>@endforeach</div><button class="btn quiet">Fotoları əlavə et</button></form>@endif
