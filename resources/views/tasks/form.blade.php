@extends('layout')
@php($new = ! $task->exists)
@section('title', $new ? 'Yeni tapşırıq' : 'Tapşırığı düzəlt')
@section('content')
<p class="crumb"><a href="{{ $new ? route('tasks') : route('tasks.show', $task->id) }}">{{ $new ? 'Tapşırıqlar' : $task->title }}</a></p>
<div class="narrow"><h1>{{ $new ? 'Yeni tapşırıq' : 'Tapşırığı düzəlt' }}</h1><p class="hint">{{ $project->title() }}</p>
<form method="post" action="{{ $new ? route('tasks.create', $project->id) : route('tasks.edit', $task->id) }}">@csrf
@if ($new)@include('partials.once')@else @method('put')<input type="hidden" name="version" value="{{ $version }}">@endif
@include('partials.input', ['name' => 'title', 'label' => 'Nə etmək lazımdır?', 'value' => $task->title, 'extra' => ['maxlength' => 200, 'placeholder' => 'Məsələn: dam örtüyünü yoxla']])
@include('partials.input', ['name' => 'assignee_id', 'label' => 'Kim edəcək?', 'value' => $task->assignee_id, 'options' => ['' => 'Seçin'] + $people->mapWithKeys(fn ($person) => [$person->id => "{$person->full_name}, {$person->roleNames()}"])->all()])
@include('partials.input', ['name' => 'due_on', 'label' => 'Son tarix', 'type' => 'date', 'value' => $task->due_on?->format('Y-m-d'), 'extra' => $new ? ['min' => today()->format('Y-m-d')] : []])
@include('partials.input', ['name' => 'site_id', 'label' => 'Bina', 'value' => $task->site_id, 'options' => $project->sites->mapWithKeys(fn ($site) => [$site->id => "{$site->code} {$site->name}"])->all()])
@include('partials.input', ['name' => 'comment', 'label' => 'Qeyd', 'textRows' => 3, 'value' => $task->comment, 'optional' => true, 'extra' => ['maxlength' => 1000]])
<button class="btn wide">{{ $new ? 'Tapşırığı ver' : 'Yadda saxla' }}</button></form></div>
@endsection
