@extends('layout')
@section('title', $title)
@section('content')
@include('cabinet.part')
@forelse ($works->getCollection()->groupBy(fn ($work) => $work->task->line->site_id) as $site => $some)<section><h2>{{ $project->sites->firstWhere('id', $site)->name }}</h2>
<table class="grid"><thead><tr><th>İş</th><th>Başlayır</th><th>Bitir</th><th class="n">Görülüb</th></tr></thead><tbody>
@foreach ($some as $work)<tr><td class="what"><strong>{{ $work->task->title }}</strong></td><td class="n" data-l="Başlayır">{{ $work->task->starts_on->format('d.m.Y') }}</td><td class="n" data-l="Bitir">{{ $work->task->ends_on->format('d.m.Y') }}</td><td class="n" data-l="Görülüb">{{ qty($work->progress()) }}%</td></tr>@endforeach</tbody></table></section>
@empty<p class="empty">Qrafik hələ təsdiqlənməyib.</p>@endforelse
@include('partials.pages', ['list' => $works, 'back' => 'Əvvəlki səhifə', 'next' => 'Növbəti səhifə'])
@endsection
