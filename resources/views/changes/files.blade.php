{{-- Photos and papers of a request. Everybody who sees the request opens them, the customer only those that were sent. --}}
@php([$photos, $papers] = $change->attachments->partition(fn ($file) => $file->mime === 'image/jpeg'))
@php([$adds, $drops, $wrong] = [$turn->may('files') && $change->attachments->count() < $change::FILES, $turn->may('edit'), collect($errors->getBag('fayllar')->all())->unique()])
@if ($adds || $change->attachments->isNotEmpty() || $wrong->isNotEmpty())<section id="fayllar"><h2>Foto və sənədlər</h2>
@include('partials.said', ['at' => 'fayllar'])
@if ($photos->isNotEmpty())<ul class="album">@foreach ($photos as $photo)<li><a href="{{ route('files.show', $photo->id) }}" target="_blank" rel="noopener"><img src="{{ route('files.tile', $photo->id) }}" alt="Foto {{ $loop->iteration }}: {{ $photo->original_name }}" loading="lazy"></a>
@if ($drops && ! $photo->visible_to_customer)<form method="post" action="{{ route('changes.file.drop', [$change->id, $photo->id]) }}">@csrf @method('delete')<button class="btn quiet" aria-label="Foto {{ $loop->iteration }}: sil">Sil</button></form>@endif
@includeWhen($photo->visible_to_customer, 'changes.opened', ['file' => $photo, 'name' => "Foto {$loop->iteration}"])</li>@endforeach</ul>@endif
@foreach ($papers as $paper)<div class="row"><strong><a href="{{ route('files.show', $paper->id) }}" target="_blank" rel="noopener">{{ $paper->original_name }}</a></strong><span class="hint">{{ $paper->user->full_name }}, {{ $paper->created_at->format('d.m.Y') }}</span>
@if ($drops && ! $paper->visible_to_customer)<form method="post" action="{{ route('changes.file.drop', [$change->id, $paper->id]) }}">@csrf @method('delete')<button class="btn quiet" aria-label="{{ $paper->original_name }}: sil">Sil</button></form>@endif
@includeWhen($paper->visible_to_customer, 'changes.opened', ['file' => $paper, 'name' => $paper->original_name])</div>@endforeach
@if ($adds)<form class="narrow left" style="margin-top:16px" method="post" action="{{ route('changes.files', $change->id) }}" enctype="multipart/form-data">@csrf
<div class="field @if ($wrong->isNotEmpty()) bad @endif"><label for="files">Fayl seçin</label><input id="files" type="file" name="files[]" multiple required accept=".jpg,.jpeg,.png,.pdf,.docx,.xlsx,.dwg"><div class="hint">Foto, məktub, ölçü sənədi. Hər biri ən çox 10 MB, cəmi {{ $change::FILES }} fayla qədər. Alış qiyməti yazılan sənədi qoymayın.</div>
@foreach ($wrong as $message)<p class="wrong" role="alert">{{ $message }}</p>@endforeach</div><button class="btn quiet">Fayl əlavə et</button></form>
@else @foreach ($wrong as $message)<p class="note error" role="alert">{{ $message }}</p>@endforeach @endif</section>@endif
