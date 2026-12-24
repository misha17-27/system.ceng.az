@extends('layout')
@section('title', $drawing->title())
@section('content')
@php($file = $drawing->attachments->first())
<p class="crumb"><a href="{{ route('drawings', $project->id) }}">Cizgilər</a></p>
<div class="head"><div><h1>{{ $drawing->title() }}</h1><p class="hint">{{ collect([$drawing::KINDS[$drawing->kind], $drawing->dated_on?->format('d.m.Y')])->filter()->implode(', ') }}. Yüklədi: {{ $drawing->user->full_name }}, {{ $drawing->created_at->format('d.m.Y') }}</p></div>@include('drawings.state')</div>
@if ($drawing->note)<p class="lines">{{ $drawing->note }}</p>@endif
@unless ($last->is($drawing))<p class="note warning">Bu, əvvəlki versiyadır. Smeta ilə versiya {{ $last->version }} müqayisə olunur. <a href="{{ route('drawings.show', $last->id) }}">Hazırkı versiyanı aç</a></p>@endunless
<div class="actions">@if ($file)<a class="btn quiet" href="{{ route('files.show', $file->id) }}" target="_blank" rel="noopener">Faylı aç</a>@endif
@if ($edits)<a class="btn quiet" href="{{ route('drawings.renew', $drawing->id) }}">Yeni versiya</a><a class="btn quiet" href="{{ route('drawings.edit', $drawing->id) }}">Düzəliş et</a>@endif</div>
@if ($versions->count() > 1)<p class="hint">Versiyalar: @foreach ($versions as $version)@php($said = "{$version->version} ({$version->created_at->format('d.m.Y')})")@if ($version->is($drawing))<b>{{ $said }}</b>@else<a href="{{ route('drawings.show', $version->id) }}">{{ $said }}</a>@endif{{ $loop->last ? '' : ', ' }}@endforeach</p>@endif

<section id="hecmler"><div class="head"><h2>Bu sənəddəki həcmlər{{ $count ? ": {$count}" : '' }}</h2>@if ($edits)<div class="actions"><a class="btn" href="{{ route('drawings.line', $drawing->id) }}">Həcm əlavə et</a><a class="btn quiet" href="{{ route('drawings.table', $drawing->id) }}">Excel cədvəli ilə</a></div>@endif</div>
@include('partials.said', ['at' => 'hecmler'])
@if ($lines->isEmpty())<p class="empty">Hələ həcm yazılmayıb.{{ $edits ? ' Faylı açın, oradakı işləri və materialları bir-bir yazın və ya Excel cədvəlini doldurun.' : '' }}</p>
@else<table class="grid"><thead><tr><th>Bina</th><th>Ad</th><th class="n">Cizgidə</th><th>Vərəq</th>@if ($last->is($drawing))<th>Smeta ilə</th>@endif @if ($edits)<th></th>@endif</tr></thead><tbody>
@foreach ($lines as $line)@php($gap = $results[$line->id] ?? null)<tr>
<td class="code">{{ $line->planned() && ! $line->is_part ? $line->planned()->code() : $line->site->code }}</td>
<td class="what"><strong>{{ $line->name }}</strong></td>
<td class="n" data-l="Cizgidə">@if ($line->quantity === null)<span class="unknown">oxunmur</span>@else{{ qty($line->quantity) }} {{ $line->unit }}@endif</td>
<td>{{ $line->place }}</td>
@if ($gap)<td>@if ($gap->kind === 'none')<span class="tag active">uyğundur</span>@else<a href="{{ route('gaps.show', [$project->id, $gap->ref]) }}">{{ $gap::KINDS[$gap->kind] }}</a><span class="hint" style="display:block">{{ $gap::STATES[$gap->state()] }}</span>@endif</td>@endif
@if ($edits)<td><a class="btn quiet" href="{{ route('drawings.line.edit', [$drawing->id, $line->id]) }}" aria-label="{{ $line->name }}: dəyiş">Dəyiş</a></td>@endif</tr>@endforeach</tbody></table>
@include('partials.pages', ['list' => $lines->fragment('hecmler'), 'back' => 'Əvvəlki səhifə', 'next' => 'Növbəti səhifə'])@endif</section>

@if ($last->is($drawing))<section><h2>Yoxlama</h2>
@if ($drawing->isChecked())<p>Sənədi {{ $drawing->checker->full_name }} yoxlayıb, {{ $drawing->checked_at->format('d.m.Y H:i') }}.</p>
@if ($edits)<form method="post" action="{{ route('drawings.read', $drawing->id) }}">@csrf<input type="hidden" name="done" value="0"><button class="btn quiet">Yoxlama bitməyib</button></form>@endif
@elseif ($edits)<p>Sənəddəki bütün işləri və materialları yazandan sonra bunu qeyd edin. O vaxta qədər təklifi təsdiqləyən rəhbər sənədin yoxlanılmadığını görəcək.</p>
<form method="post" action="{{ route('drawings.read', $drawing->id) }}">@csrf<input type="hidden" name="done" value="1"><button class="btn quiet">Sənəd tam yoxlanıldı</button></form>
@else<p>Bu sənəd hələ tam yoxlanılmayıb.</p>@endif</section>@endif
@if ($edits)<hr>@include('partials.danger', ['bag' => 'sil', 'action' => route('drawings.drop', $drawing->id), 'text' => $drawing->version > 1 ? "Versiya {$drawing->version} sil" : 'Sənədi sil', 'question' => ($drawing->version > 1 ? 'Bu versiya və onun həcmləri silinəcək, əvvəlki versiya yenidən hazırkı olacaq.' : 'Fayl və ondan yazılan həcmlər silinəcək.').' Bunu geri qaytarmaq olmaz.', 'yes' => 'Bəli, sil', 'deletes' => true, 'mark' => $drawing->mark()])@endif
@endsection
