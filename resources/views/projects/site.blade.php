@extends('layout')
@section('title', 'Yeni bina')
@section('content')
<div class="narrow"><p class="crumb"><a href="{{ route('projects.show', $project->id) }}">{{ $project->title() }}</a></p><h1>Yeni bina və ya sahə</h1>
<form method="post">@csrf
@include('partials.input', ['name' => 'code', 'label' => 'Kod', 'hint' => 'Məsələn: B01. Sonra dəyişmir.'])
@include('partials.input', ['name' => 'name', 'label' => 'Ad'])
<div class="actions"><button class="btn">Əlavə et</button><a class="btn quiet" href="{{ route('projects.show', $project->id) }}">Geri</a></div></form></div>
@endsection
