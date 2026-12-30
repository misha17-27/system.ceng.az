@extends('layout')
@section('title', 'Binalar arası köçürmə')
@section('content')
<p class="crumb"><a href="{{ route('projects.show', $project->id) }}">{{ $project->title() }}</a></p>
<h1>Binalar arası köçürmə</h1>
@forelse ($transfers as $transfer)<a class="row" href="{{ route('transfers.show', $transfer->id) }}"><strong>{{ $transfer->item()->name }}, {{ $transfer->amount() }}</strong><span class="hint">{{ $transfer->way() }}<br>№ {{ $transfer->number }}, {{ $transfer->happened_on->format('d.m.Y') }}</span>@include('partials.status', ['status' => $transfer->status, 'names' => $transfer::names($project)])</a>
@empty<p class="empty">Hələ köçürmə yoxdur.@if (! $project->isClosed() && auth()->user()->reservesStock()) Bir binanın materialını başqasına vermək üçün onu <a href="{{ route('stock', $project->id) }}">anbarda</a> açın və “Başqa binaya ver” düyməsini basın.@endif</p>@endforelse
@include('partials.pages', ['list' => $transfers])
@endsection
