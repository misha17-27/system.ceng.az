@extends('layout')
@section('title', 'Yekun hesabatlar')
@section('content')
@include('partials.tabs')
<h1>Yekun hesabatlar</h1>
<div>@foreach ($reports as $key => [$name, , , $route])<a class="row" href="{{ route("summary.{$route}") }}"><strong>{{ $name }}</strong><span class="hint">{{ $about[$key] }}</span></a>@endforeach</div>
@endsection
