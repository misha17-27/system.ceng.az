@extends('layout')
@section('title', $visit->title())
@section('content')
<p class="crumb"><a href="{{ route('preparations', $project->id) }}#baxis">{{ $project->title() }}</a></p>
<div class="head"><div><h1>{{ $visit->title() }}</h1><p class="hint">Yazıb: {{ $visit->user->full_name }}, {{ $visit->created_at->format('d.m.Y') }}</p></div>@if ($edits)<a class="btn quiet" href="{{ route('visits.edit', $visit->id) }}">Düzəliş et</a>@endif</div>
@foreach (['participants' => 'İştirakçılar', 'state' => 'Obyektin vəziyyəti', 'access_limits' => 'Giriş məhdudiyyətləri', 'measurements' => 'İlkin ölçülər'] as $what => $name)@if (filled($visit->$what))<section style="margin-top:22px"><h2>{{ $name }}</h2><p class="lines" style="margin-top:0">{{ $visit->$what }}</p></section>@endif
@endforeach

@if ($edits || $visit->attachments->isNotEmpty())<section id="fotolar"><h2>Fotolar</h2>
@include('partials.photos', ['photos' => $visit->attachments, 'most' => $visit::PHOTOS, 'add' => route('visits.photos', $visit->id), 'remove' => fn ($photo) => route('visits.photo', [$visit->id, $photo->id])])</section>@endif

@if ($checks)<section id="hecmler"><div class="head"><h2>Aşkar edilən əlavə işlər</h2>@if ($notes)<a class="btn" href="{{ route('drawings.line', $visit->drawing_id) }}">Əlavə iş yaz</a>@endif</div>
@include('partials.said', ['at' => 'hecmler'])
@if ($lines->isEmpty())<p class="empty">Əlavə iş yazılmayıb.{{ $notes ? ' Smetada nəzərdə tutulmayan iş görmüsünüzsə, onu yazın: smeta yoxlamasına sual kimi düşəcək.' : '' }}</p>
@else<table class="grid"><thead><tr><th>Bina</th><th>İş</th><th class="n">Həcmi</th><th>Harada</th><th>Smeta ilə</th>@if ($notes)<th></th>@endif</tr></thead><tbody>
@foreach ($lines as $line)@php($gap = $results[$line->id])<tr><td class="code">{{ $line->site->code }}</td><td class="what"><strong>{{ $line->name }}</strong></td>
<td class="n" data-l="Həcmi">@if ($line->quantity === null)<span class="unknown">məlum deyil</span>@else{{ qty($line->quantity) }} {{ $line->unit }}@endif</td><td>{{ $line->place }}</td>
<td><a href="{{ route('gaps.show', [$project->id, $gap->ref]) }}">{{ $gap::KINDS[$gap->kind] }}</a><span class="hint" style="display:block">{{ $gap::STATES[$gap->state()] }}</span></td>
@if ($notes)<td><a class="btn quiet" href="{{ route('drawings.line.edit', [$visit->drawing_id, $line->id]) }}" aria-label="{{ $line->name }}: dəyiş">Dəyiş</a></td>@endif</tr>@endforeach</tbody></table>
<p class="hint">Hər iş üzrə qərarı “<a href="{{ route('check', $project->id) }}">Cizgi ilə yoxlama</a>” bölməsində yazın: əlavə işdir, qiymətə daxildir və ya sifarişçi edir.</p>@endif</section>@endif
@if ($edits)<hr>@include('partials.danger', ['bag' => 'sil', 'action' => route('visits.drop', $visit->id), 'text' => 'Baxışı sil', 'question' => 'Baxış, fotolar və aşkar edilən işlər onların qərarları ilə birlikdə silinəcək. Bunu geri qaytarmaq olmaz.', 'yes' => 'Bəli, sil', 'deletes' => true, 'mark' => $visit->mark()])@endif
@endsection
