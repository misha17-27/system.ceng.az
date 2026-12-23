@extends('layout')
@section('title', 'Material sifarişləri')
@section('content')
<p class="crumb"><a href="{{ route('projects.show', $project->id) }}">{{ $project->title() }}</a></p>
<div class="head"><h1>Material sifarişləri</h1>@if (auth()->user()->editsRequests() && ! $project->isClosed())<a class="btn" href="{{ route('requests.create', $project->id) }}">Material sifariş et</a>@endif</div>
@forelse ($requests as $found)<a class="row" href="{{ route('requests.show', $found->id) }}"><strong>Sifariş № {{ $found->number }}</strong><span class="hint">{{ $found->user->full_name }}, {{ ($found->sent_at ?? $found->created_at)->format('d.m.Y') }}, {{ $found->lines_count }} material</span>@include('partials.status', ['status' => $found->status, 'names' => $found::STATUSES])</a>
@empty<p class="empty">@if ($project->isClosed())Bu layihədə sifariş olmayıb.@else Hələ sifariş yoxdur. @can('edit-requests')Lazım olan materialı seçin, miqdarını yazın və göndərin.@else Sahədən sifariş gələndə burada görünəcək.@endcan @endif</p>@endforelse
@include('partials.pages', ['list' => $requests])
@endsection
