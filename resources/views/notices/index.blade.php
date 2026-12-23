@extends('layout')
@section('title', 'Bildirişlər')
@section('content')
<div class="head"><h1>Bildirişlər</h1>@if ($notices->contains('read_at', null))<form method="post" action="{{ route('notices.read') }}">@csrf<button class="btn quiet">Hamısını oxunmuş et</button></form>@endif</div>
<div>@forelse ($notices as $notice)<a class="row" href="{{ route('notices.open', $notice->id) }}"><strong>{{ $notice::TYPES[$notice->type] }}</strong><span class="hint">{{ $notice->data['text'] }}<br>{{ $notice->project->title() }}, {{ $notice->created_at->format('d.m.Y H:i') }}</span>@if ($notice->read_at === null)<span class="tag preparing">Yeni</span>@endif</a>
@empty<p class="empty">Hələ bildiriş yoxdur. Sizdən bir iş gözlənəndə burada görünəcək.</p>@endforelse</div>
@include('partials.pages', ['list' => $notices])
@endsection
