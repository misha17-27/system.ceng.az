@extends('layout')
@section('title', 'Layihə')
@section('content')
<div class="narrow"><h1>{{ $project->exists ? $project->title() : 'Yeni layihə' }}</h1>
<form method="post" action="{{ $project->exists ? route('projects.update', $project->id) : route('projects.store') }}">@csrf @if ($project->exists) @method('put')@include('partials.mark')@else @include('partials.once') @endif
@include('partials.input', ['name' => 'name', 'label' => 'Layihənin adı', 'value' => $project->name])
@include('partials.input', ['name' => 'customer_id', 'label' => 'Sifarişçi', 'value' => $project->customer_id, 'options' => ['' => 'Seçin'] + $customers->all()])
@include('partials.input', ['name' => 'address', 'label' => 'Obyektin ünvanı', 'value' => $project->address, 'optional' => true])
@include('partials.input', ['name' => 'status', 'label' => 'Status', 'value' => $project->status, 'options' => $project::STAGES, 'hint' => $project->exists ? 'Layihəni bağlamaq üçün düymə layihə səhifəsinin sonundadır.' : null])
@include('partials.input', ['name' => 'handed_on', 'label' => 'Təhvil günü', 'type' => 'date', 'value' => $project->handed_on?->format('Y-m-d'), 'optional' => true, 'extra' => ['max' => today()->format('Y-m-d')], 'hint' => 'Yalnız “Təhvil verilib” statusu üçün yazılır.'])
@include('partials.input', ['name' => 'starts_on', 'label' => 'Başlanğıc', 'type' => 'date', 'value' => $project->starts_on?->format('Y-m-d'), 'optional' => true])
@include('partials.input', ['name' => 'ends_on', 'label' => 'Bitmə', 'type' => 'date', 'value' => $project->ends_on?->format('Y-m-d'), 'optional' => true,
  'hint' => $project->contract ? "Müqavilə üzrə son gün: {$project->contract->endsOn()->format('d.m.Y')}. Burada yazılan gün müqaviləni dəyişmir." : null])
<div class="actions"><button class="btn">Yadda saxla</button><a class="btn quiet" href="{{ $project->exists ? route('projects.show', $project->id) : route('home') }}">Geri</a></div></form></div>
@endsection
