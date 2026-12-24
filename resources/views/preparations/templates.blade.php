@extends('layout')
@section('title', 'Hazırlıq işlərinin siyahıları')
@section('content')
<p class="crumb"><a href="{{ route('home') }}">Layihələr</a></p>
<div class="head"><h1>Hazırlıq işlərinin siyahıları</h1><a class="btn" href="{{ route('preparations.templates.create') }}">Yeni siyahı</a></div>
<p>Bir dəfə yazın, sonra hər layihədə götürün. Fərqli obyektlər üçün fərqli siyahı saxlamaq olar.</p>
@foreach ($templates as $template)@php($rows = collect($template->rows()))<a class="row" href="{{ route('preparations.templates.edit', $template->id) }}"><strong>{{ $template->name }}</strong><span class="hint">{{ Str::limit($rows->pluck('title')->implode(', '), 160) }}</span><b>{{ $rows->count() }} iş</b></a>
@endforeach
@if ($templates->isEmpty())<p class="empty">Hələ siyahı yoxdur. “Yeni siyahı” düyməsini basın və ya layihənin hazırlıq işlərini siyahı kimi saxlayın.</p>@endif
@endsection
