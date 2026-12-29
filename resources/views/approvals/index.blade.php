@extends('layout')
@section('title', 'Sifarişçinin təsdiqi')
@section('content')
<p class="crumb"><a href="{{ route('projects.show', $project->id) }}">{{ $project->title() }}</a></p>
<div class="head"><h1>Sifarişçinin təsdiqi</h1>@if ($edits)<a class="btn" href="{{ route('approvals.create', $project->id) }}">Yeni sorğu</a>@endif</div>
<p>Burada sifarişçiyə hansı materialı almaq istədiyiniz yazılır: fotosu, markası, miqdarı. O razı olandan sonra material alınır.</p>
@if (! $isRuled)<p class="note">Sifarişçinin nəyi təsdiq etməli olduğu yazılmayıb, ona görə sistem təsdiqi yalnız sorğu göndərdiyiniz materiallar üçün gözləyir.@if ($sets && ! $project->isClosed()) <a href="{{ route('approvals.rules', $project->id) }}">Nə təsdiq olunmalıdır?</a>@endif</p>@endif
@if ($people->isEmpty() && ($isRuled || $approvals->isNotEmpty()) && ! $project->isClosed())<p class="note warning">Sifarişçi tərəfdən təsdiq edən şəxs seçilməyib. Cavabı yalnız kağız üzərində almaq olar.@if ($sets) <a href="{{ route('approvals.rules', $project->id) }}#numayende">Şəxsi seçin</a>@endif</p>@endif
@if ($lost->isNotEmpty())<p class="note warning">{{ $lost->map(fn ($section) => "“{$section}”")->implode(', ') }}: smetada {{ $lost->count() > 1 ? 'bu bölmələr' : 'bu bölmə' }} üzrə material yoxdur. Adı dəyişibsə, yeni adı ilə seçilməlidir.@if ($sets) <a href="{{ route('approvals.rules', $project->id) }}">Bölmələrə baxın</a>@endif</p>@endif
@if ($lacking->isNotEmpty())<section id="sorgusuz" style="margin-top:28px"><h2>Sorğu hazırlanmalıdır</h2><p>Bu materiallar sahədən istənilib, amma sifarişçinin təsdiqi yoxdur. Təsdiqsiz almaq olmaz. Sorğu hazırlamaq üçün materialın üzərinə basın.</p>
@foreach ($lacking as $one)@php($item = $one->line->item())<a class="row" href="{{ route('approvals.create', [$project->id, 'movqe' => $item->ref()]) }}"><strong><span class="code">{{ $item->code() }}</span> {{ $item->name }}</strong><span class="hint">{{ $one->line->needed_on->format('d.m.Y') }} tarixinə lazımdır</span><span class="tag preparing">{{ $one->state === 'cancelled' ? 'Sorğu ləğv edilib' : 'Sorğu yoxdur' }}</span></a>
@endforeach
@include('partials.pages', ['list' => $lacking, 'back' => 'Əvvəlkilər', 'next' => 'Növbətilər'])</section>@endif
<section id="sorgular" style="margin-top:28px"><h2>Sorğular</h2>
@forelse ($approvals as $approval)<a class="row" href="{{ route('approvals.show', $approval->id) }}"><strong>№ {{ $approval->number }}{{ $approval->version > 1 ? ", versiya {$approval->version}" : '' }}. {{ $approval->name() }}</strong><span class="hint">{{ $approval->places() }}, {{ $approval->amount() }}<br>@include('approvals.when')</span>@include('partials.status', ['status' => $approval->status, 'names' => $approval::STATUSES])</a>
@empty @if ($approvals->onFirstPage())<p class="empty">Hələ sorğu yoxdur.{{ $edits ? ' Sifarişçinin görməli olduğu materialı seçin: “Yeni sorğu” düyməsini basın.' : '' }}</p>@endif @endforelse
@include('partials.pages', ['list' => $approvals])</section>
<div class="actions" style="margin-top:28px">@if ($sets)<a class="btn quiet" href="{{ route('approvals.rules', $project->id) }}">Nə təsdiq olunmalıdır?</a>@endif @if ($approvals->isNotEmpty())<a class="btn quiet" href="{{ route('approvals.excel', $project->id) }}">Tarixçə, Excel</a>@endif</div>
@endsection
