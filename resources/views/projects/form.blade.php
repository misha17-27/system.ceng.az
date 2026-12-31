@extends('layout')
@section('title', 'Layihə')
@section('content')
<div class="narrow"><h1>{{ $project->exists ? $project->title() : 'Yeni layihə' }}</h1>
<form method="post" action="{{ $project->exists ? route('projects.update', $project->id) : route('projects.store') }}">@csrf @if ($project->exists) @method('put')@include('partials.mark')@else @include('partials.once') @endif
@include('partials.input', ['name' => 'name', 'label' => 'Layihənin adı', 'value' => $project->name])
@include('partials.input', ['name' => 'customer_id', 'label' => 'Sifarişçi', 'value' => $project->customer_id, 'options' => ['' => 'Seçin'] + $customers->all()])
@include('partials.input', ['name' => 'address', 'label' => 'Obyektin ünvanı', 'value' => $project->address, 'optional' => true])
@if ($project->status === 'handed')<dl class="sums small"><div><dt>Təhvil günü</dt><dd>{{ $project->handed_on?->format('d.m.Y') ?? 'günü yazılmayıb' }}</dd></div></dl><p><a href="{{ route('projects.finish', $project->id) }}">Təhvil və bağlanış</a></p>
@else @include('partials.input', ['name' => 'status', 'label' => 'Status', 'value' => $project->status, 'options' => $project::STAGES, 'hint' => $project->exists ? 'Obyekti təhvil vermək və ya layihəni bağlamaq üçün layihənin səhifəsində “Təhvil və bağlanış” sözünə basın.' : null])@endif
@include('partials.input', ['name' => 'starts_on', 'label' => 'Başlanğıc', 'type' => 'date', 'value' => $project->starts_on?->format('Y-m-d'), 'optional' => true])
@include('partials.input', ['name' => 'ends_on', 'label' => 'Bitmə', 'type' => 'date', 'value' => $project->ends_on?->format('Y-m-d'), 'optional' => true,
  'hint' => $project->contract ? "Müqavilə üzrə son gün: {$project->contract->endsOn()->format('d.m.Y')}. Burada yazılan gün müqaviləni dəyişmir." : null])
<div class="actions"><button class="btn">Yadda saxla</button><a class="btn quiet" href="{{ $project->exists ? route('projects.show', $project->id) : route('home') }}">Geri</a></div></form></div>
@endsection
