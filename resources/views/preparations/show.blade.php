@extends('layout')
@section('title', $work->title)
@section('content')
@php($mine = $work->responsible_id === auth()->id())
@php($late = $work->daysLate())
<p class="crumb"><a href="{{ route('preparations', $project->id) }}">Hazırlıq işləri</a></p>
<div class="head"><div><h1>{{ $work->title }}</h1><p class="hint">{{ $work::AREAS[$work->area] }}. <a href="{{ route('projects.show', $project->id) }}">{{ $project->title() }}</a></p></div>@include('partials.status', ['status' => $work->state(), 'names' => $work::STATUSES])</div>
<dl class="sums"><div><dt>Məsul şəxs</dt><dd>{{ $work->responsible->full_name }}</dd></div><div><dt>Plan tarixi</dt><dd class="{{ $work->state() === 'late' ? 'loss' : '' }}">{{ $work->planned_on->format('d.m.Y') }}@if ($late && $work->isOpen()) <span class="partial">{{ $late }} gün gecikir</span>@endif</dd></div>
@if ($work->done_on)<div><dt>Faktiki tarix</dt><dd>{{ $work->done_on->format('d.m.Y') }}@if ($late) <span class="partial">{{ $late }} gün gec</span>@endif</dd></div>@endif
@can('see-costs')<div><dt>Xərc</dt><dd>@if ($work->cost === null)<span class="unknown">məlum deyil</span>@else{{ azn($work->cost) }} AZN @endif</dd></div>@endcan</dl>
@if ($work->resource)<p><strong>Tələb olunan resurs:</strong> {{ $work->resource }}</p>@endif
@if ($work->status === 'skipped')<p class="note warning">Bu iş lazım deyil. Səbəb: {{ $work->skip_reason }}</p>@endif
@if ($work->proof)<p class="note lines">{{ $work->proof }}</p>@endif
@if ($work->finisher)<p class="hint">Hazır olduğunu qeyd edib: {{ $work->finisher->full_name }}</p>@endif

@if ($moves && $work->isOpen())@php($wrong = collect($errors->get('files*'))->flatten()->unique())<section style="margin-top:28px"><h2>İş hazırdırsa</h2>
<form class="narrow left" style="margin-bottom:0" method="post" action="{{ route('preparations.move', $work->id) }}" enctype="multipart/form-data">@csrf
@include('partials.input', ['name' => 'done_on', 'label' => 'Nə vaxt hazır olub?', 'type' => 'date', 'value' => today()->format('Y-m-d'), 'extra' => ['max' => today()->format('Y-m-d')]])
@include('partials.input', ['name' => 'proof', 'label' => 'Bunu nə göstərir?', 'textRows' => 3, 'optional' => true, 'extra' => ['maxlength' => 1000], 'hint' => 'Qısa yazın və ya aşağıda sənəd, foto əlavə edin. Adətən bu olur: '.$work::PROOFS[$work->area].'.'])
<div class="field @if ($wrong->isNotEmpty()) bad @endif"><label for="files">Sənəd və ya foto <span class="hint">istəyə bağlı</span></label><input id="files" type="file" name="files[]" multiple accept=".pdf,.docx,.xlsx,.dwg,.jpg,.jpeg,.png"><div class="hint">Hər biri ən çox 10 MB, bir dəfəyə {{ $files }} fayla qədər. Faylı layihənin bütün əməkdaşları görəcək: qiymət yazılan sənədi bura qoymayın.</div>
@foreach ($wrong as $message)<p class="wrong" role="alert">{{ $message }}</p>@endforeach @if ($errors->any())<p class="hint">Fayl seçmişdinizsə, onu yenidən seçin.</p>@endif</div>
<div class="actions"><button class="btn" name="action" value="done">Hazırdır</button>@if ($work->status === 'new')<button class="btn quiet" name="action" value="start" formnovalidate>{{ $mine ? 'İşə başladım' : 'İş başlanıb' }}</button>@endif</div></form></section>@endif

@if ($work->attachments->isNotEmpty() || $moves && ! $work->isOpen())<section id="fayllar"><h2>Sübut sənədləri</h2>
@include('partials.said', ['at' => 'fayllar'])
@forelse ($work->attachments as $file)<div class="row"><strong><a href="{{ route('files.show', $file->id) }}" target="_blank" rel="noopener">{{ $file->original_name }}</a></strong><span class="hint">{{ $file->created_at->format('d.m.Y') }}</span>
@if ($moves)<div class="actions">@include('partials.danger', ['bag' => "sil{$file->id}", 'action' => route('preparations.detach', [$work->id, $file->id]), 'text' => 'Sil', 'question' => 'Fayl sistemdən silinəcək.', 'yes' => 'Bəli, sil', 'deletes' => true])</div>@endif</div>
@empty<p class="empty">Fayl əlavə edilməyib.</p>@endforelse
@if ($moves && ! $work->isOpen())@php($wrong = collect($errors->getBag('fayllar')->all())->unique())
<form class="narrow left" style="margin-top:20px" method="post" action="{{ route('preparations.attach', $work->id) }}" enctype="multipart/form-data">@csrf
<div class="field @if ($wrong->isNotEmpty()) bad @endif"><label for="more">Fayl seçin</label><input id="more" type="file" name="files[]" multiple required accept=".pdf,.docx,.xlsx,.dwg,.jpg,.jpeg,.png"><div class="hint">PDF, DOCX, XLSX, DWG, JPG və ya PNG. Hər biri ən çox 10 MB. Qiymət yazılan sənədi bura qoymayın.</div>
@foreach ($wrong as $message)<p class="wrong" role="alert">{{ $message }}</p>@endforeach</div><button class="btn quiet">Fayl əlavə et</button></form>@endif</section>@endif

@if ($edits)<div class="actions" style="margin-top:28px">@if ($work->isOpen())<a class="btn quiet" href="{{ route('preparations.edit', $work->id) }}">Düzəliş et</a>
@include('partials.danger', ['bag' => 'lazim-deyil', 'action' => route('preparations.skip', $work->id), 'text' => 'Lazım deyil', 'question' => 'Bu obyektdə həmin iş görülməyəcək. Niyə lazım deyil?', 'yes' => 'Bəli, lazım deyil', 'mark' => $version])
@else @include('partials.danger', ['bag' => 'ac', 'action' => route('preparations.reopen', $work->id), 'text' => 'Yenidən aç', 'question' => $work->status === 'done' ? 'İş əslində hazır deyilsə, siyahıya açıq iş kimi qayıdacaq. Nə çatmır?' : 'İş siyahıya açıq iş kimi qayıdacaq. Niyə lazım oldu?', 'yes' => 'Bəli, yenidən aç', 'mark' => $version])@endif</div>@endif
@endsection
