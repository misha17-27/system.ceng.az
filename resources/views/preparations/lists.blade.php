@extends('layout')
@section('title', 'Hazır siyahıdan götür')
@section('content')
<p class="crumb"><a href="{{ route('preparations', $project->id) }}">Hazırlıq işləri</a></p>
<h1>Hansı siyahını götürək?</h1><p class="hint">{{ $project->title() }}</p>
@forelse ($templates as $template)@php($rows = collect($template->rows()))<a class="row" href="{{ route('preparations.pick', [$project->id, 'siyahi' => $template->id]) }}"><strong>{{ $template->name }}</strong><span class="hint">{{ Str::limit($rows->pluck('title')->implode(', '), 160) }}</span><b>{{ $rows->count() }} iş</b></a>
@empty<p class="empty">Şirkətin hazır siyahısı yoxdur. Onu bir dəfə yazın, sonra hər layihədə götürün.</p>
<div class="actions" style="margin-top:14px"><a class="btn" href="{{ route('preparations.templates.create') }}">Siyahı yaz</a></div>@endforelse
@endsection
