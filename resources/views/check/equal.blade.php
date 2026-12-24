@extends('layout')
@section('title', 'Smetaya uyğun olanlar')
@section('content')
<p class="crumb"><a href="{{ route('check', $project->id) }}">Cizgi ilə yoxlama</a></p><h1>Smetaya uyğun olanlar</h1><p>Bu mövqelərin həcmi cizgidə və smetada eynidir.</p>
@include('check.tiles')
@include('check.rows', ['list' => $gaps])
@if ($gaps->isEmpty())<p class="empty">Hələ belə mövqe yoxdur.</p>@endif
@endsection
