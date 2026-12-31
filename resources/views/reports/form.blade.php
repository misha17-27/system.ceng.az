@extends('layout')
@section('title', 'Gündəlik hesabat')
@section('content')
<div class="narrow"><p class="crumb"><a href="{{ $report->exists ? route('reports.show', $report->id) : route('reports', $project->id) }}">{{ $report->exists ? $report->title() : 'Gündəlik hesabatlar' }}</a></p>
<h1>{{ $report->exists ? 'Hesabata düzəliş' : 'Yeni hesabat' }}</h1><p>{{ $project->title() }}@if ($report->exists), {{ $report->site->code }} {{ $report->site->name }}@endif</p>
<form method="post" action="{{ $report->exists ? route('reports.edit', $report->id) : route('reports.create', $project->id) }}">@csrf
@if ($report->exists)@method('put')@else @include('partials.once')
@include('partials.input', ['name' => 'site_id', 'label' => 'Bina', 'value' => $report->site_id, 'options' => ['' => 'Seçin'] + $sites->mapWithKeys(fn ($site) => [$site->id => "{$site->code} {$site->name}"])->all()])
@endif
@include('partials.input', ['name' => 'work_date', 'label' => 'Tarix', 'type' => 'date', 'value' => $report->work_date->format('Y-m-d'), 'extra' => ['max' => today()->format('Y-m-d')]])
@include('partials.input', ['name' => 'weather', 'label' => 'Hava', 'value' => $report->weather, 'options' => ['' => 'Seçin'] + $report::WEATHER])
@include('partials.input', ['name' => 'workers', 'label' => 'Neçə nəfər işləyib?', 'value' => $report->exists ? $report->workers : $people->left, 'extra' => ['inputmode' => 'numeric', 'autocomplete' => 'off', 'maxlength' => 5],
    'hint' => ! $people->isKept ? null : ($people->came === null ? "{$report->work_date->format('d.m.Y')} üçün davamiyyət hələ yazılmayıb." : "Davamiyyətdə {$report->work_date->format('d.m.Y')} üçün: {$people->came} nəfər.".($people->written ? " Başqa hesabatlarda yazılıb: {$people->written}." : ''))])
@include('partials.input', ['name' => 'idle_reason', 'label' => 'İş dayanıbsa, səbəbi', 'value' => $report->idle_reason, 'optional' => true, 'extra' => ['maxlength' => 300]])
@include('partials.input', ['name' => 'lost_hours', 'label' => 'Neçə saat itirilib?', 'value' => $report->lost_hours === null ? '' : qty($report->lost_hours), 'optional' => true, 'extra' => ['inputmode' => 'decimal', 'autocomplete' => 'off']])
@include('partials.input', ['name' => 'plan_tomorrow', 'label' => 'Sabah üçün plan', 'value' => $report->plan_tomorrow, 'optional' => true, 'textRows' => 3, 'extra' => ['maxlength' => 1000]])
<button class="btn wide">{{ $report->exists ? 'Yadda saxla' : 'Davam et' }}</button></form></div>
@endsection
