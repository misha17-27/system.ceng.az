@extends('layout')
@section('title', 'Sifarişçi nəyi görsün?')
@section('content')
@php([$sections, $pages] = [App\Support\Control\Cabinet::SECTIONS, App\Support\Control\Cabinet::PAGES])
<p class="crumb"><a href="{{ route('cabinet.show', $project->id) }}">Sifarişçinin kabineti</a></p>
<h1>Sifarişçi nəyi görsün?</h1><p class="hint">{{ $project->title() }}. Sifarişçi yalnız burada açılanları görür. Qalan hər şey bağlıdır.</p>
<section id="bolmeler"><form method="post" action="{{ route('cabinet.sections', $project->id) }}">@csrf @include('partials.mark')
@foreach ($sections as $section => $name)<div class="row">@if ($edits)<label class="check"><input type="checkbox" name="sections[]" value="{{ $section }}" @checked(old('version') !== null ? in_array($section, (array) old('sections', []), true) : $project->opens($section))> <strong>{{ $name }}</strong></label>@else<strong>{{ $name }}</strong><span class="tag {{ $project->opens($section) ? 'active' : '' }}">{{ $project->opens($section) ? 'Sifarişçi görür' : 'Bağlıdır' }}</span>@endif
<a href="{{ route($pages[$section], $project->id) }}">{{ $project->opens($section) ? 'Sifarişçi belə görür' : 'Sifarişçi belə görəcək' }}</a></div>@endforeach
@if ($edits)<div class="actions" style="margin-top:16px"><button class="btn">Yadda saxla</button></div>@endif</form></section>
<section id="fotolar"><h2>Təsdiqlənmiş hesabatların fotoları</h2>
@include('partials.said', ['at' => 'fotolar'])
@if ($photos->isEmpty())<p class="empty">Hələ foto yoxdur. Fotolar gündəlik hesabat təsdiqlənəndən sonra burada görünür.</p>@else
<form method="post" action="{{ route('cabinet.photos', $project->id) }}">@csrf
<ul class="album">@foreach ($photos as $photo)@php($caption = $photo->attachable->work_date->format('d.m.Y').', '.$photo->attachable->site->name)<li><a href="{{ route('files.show', $photo->id) }}" target="_blank" rel="noopener"><img src="{{ route('files.tile', $photo->id) }}" alt="Foto: {{ $caption }}" loading="lazy"></a><p class="hint">{{ $caption }}</p>
@if ($edits)<input type="hidden" name="shown[{{ $photo->id }}]" value="{{ $photo->visible_to_customer ? 1 : 0 }}"><label class="check"><input type="checkbox" name="ticked[]" value="{{ $photo->id }}" @checked($photo->visible_to_customer)> Sifarişçi görsün</label>@else<span class="tag plain {{ $photo->visible_to_customer ? 'active' : '' }}">{{ $photo->visible_to_customer ? 'Sifarişçi görür' : 'Bağlıdır' }}</span>@endif</li>@endforeach</ul>
@if ($edits)<button class="btn quiet">Seçimi yadda saxla</button>@endif</form>
@include('partials.pages', ['list' => $photos])@endif</section>
<section id="senedler"><h2>Sənədlər</h2>
@forelse ($documents as $file)<div class="row"><strong><a href="{{ route('files.show', $file->id) }}" target="_blank" rel="noopener">{{ $file->original_name }}</a></strong><span class="hint">{{ $file->user->full_name }}, {{ $file->created_at->format('d.m.Y') }}<br><span class="tag {{ $file->visible_to_customer ? 'active' : '' }}">{{ $file->visible_to_customer ? 'Sifarişçi görür' : 'Bağlıdır' }}</span></span>
@if ($edits)<div class="actions"><form method="post" action="{{ route('cabinet.open', [$project->id, $file->id]) }}">@csrf<input type="hidden" name="open" value="{{ $file->visible_to_customer ? 0 : 1 }}"><button class="btn quiet">{{ $file->visible_to_customer ? 'Sifarişçidən gizlət' : 'Sifarişçiyə aç' }}</button></form>
@include('partials.danger', ['bag' => "sil{$file->id}", 'action' => route('cabinet.drop', [$project->id, $file->id]), 'text' => 'Sil', 'question' => 'Sənəd sistemdən silinəcək.', 'yes' => 'Bəli, sil', 'deletes' => true])</div>@endif</div>
@empty<p class="empty">Hələ sənəd yoxdur.{{ $edits ? ' Müqavilə, cizgi və ya icazəni aşağıda əlavə edin.' : '' }}</p>@endforelse
@if ($edits)<form class="narrow left" style="margin-top:20px" method="post" action="{{ route('cabinet.upload', $project->id) }}" enctype="multipart/form-data">@csrf
@include('partials.input', ['name' => 'file', 'label' => 'Yeni sənəd', 'type' => 'file', 'hint' => 'JPG, PNG və ya PDF, ən çox 10 MB. Siz açana qədər sifarişçi onu görmür.', 'extra' => ['accept' => 'image/jpeg,image/png,application/pdf']])
<button class="btn quiet">Sənədi əlavə et</button></form>@endif</section>
<section id="hesabatlar"><h2>Gündəlik hesabatlar</h2>
@include('partials.said', ['at' => 'hesabatlar'])
@if ($reports->isEmpty())<p class="empty">Hələ təsdiqlənmiş hesabat yoxdur.</p>@else
@unless ($project->opens('hesabatlar'))<p class="note">“{{ $sections['hesabatlar'] }}” bölməsi bağlıdır: seçdiklərinizi sifarişçi hələ görmür.</p>@endunless
<form method="post" action="{{ route('cabinet.shown', $project->id) }}">@csrf
@foreach ($reports as $report)@php($name = $report->work_date->format('d.m.Y').', '.$report->site->name)<div class="row">@if ($edits)<input type="hidden" name="shown[{{ $report->id }}]" value="{{ $report->visible_to_customer ? 1 : 0 }}"><label class="check"><input type="checkbox" name="ticked[]" value="{{ $report->id }}" @checked($report->visible_to_customer)> <strong>{{ $name }}</strong></label>@else<strong>{{ $name }}</strong><span class="tag {{ $report->visible_to_customer ? 'active' : '' }}">{{ $report->visible_to_customer ? 'Sifarişçi görür' : 'Bağlıdır' }}</span>@endif
<a href="{{ route('reports.show', $report->id) }}">Hesabata bax</a></div>@endforeach
@if ($edits)<div class="actions" style="margin-top:16px"><button class="btn quiet">Seçimi yadda saxla</button></div>@endif</form>
@include('partials.pages', ['list' => $reports])@endif</section>
@endsection
