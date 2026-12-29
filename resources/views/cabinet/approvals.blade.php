@extends('layout')
@section('title', 'Materialların təsdiqi')
@section('content')
@if (! auth()->user()->isOutsider())<p class="note">Sifarişçi bu səhifəni belə görür.@can('see-approvals') <a href="{{ route('approvals', $project->id) }}">Əməkdaşların səhifəsi</a>@endcan</p>@endif
<p class="crumb"><a href="{{ route('cabinet.show', $project->id) }}">{{ $project->name }}</a></p>
<h1>Materialların təsdiqi</h1>
@forelse ($approvals as $approval)@include('cabinet.question')
@empty @if ($approvals->onFirstPage())<p class="empty">Hələ sizdən heç nə soruşulmayıb. Təsdiq lazım olanda burada görünəcək.</p>@endif @endforelse
@include('partials.pages', ['list' => $approvals])
@endsection
