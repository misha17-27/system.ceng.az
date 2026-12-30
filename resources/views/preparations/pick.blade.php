@extends('layout')
@section('title', 'Hazır siyahıdan götür')
@section('content')
@php($again = old('siyahi') !== null)
@php($persons = ['' => 'Seçin'] + $people->mapWithKeys(fn ($person) => [$person->id => "{$person->full_name}, {$person->roleNames()}"])->all())
<div class="narrow"><p class="crumb"><a href="{{ $several ? route('preparations.pick', $project->id) : route('preparations', $project->id) }}">{{ $several ? 'Başqa siyahı seç' : 'Hazırlıq işləri' }}</a></p>
<h1>{{ $template->name }}</h1><p class="hint">{{ $project->title() }}</p>
<p>Bu obyektdə lazım olmayan işin işarəsini götürün. Hər sahə üçün məsul şəxsi və tarixi seçin: sonra hər işdə ayrıca dəyişmək olar.</p>
@if ($errors->has('ticked*'))<p class="note error" role="alert">{{ collect($errors->get('ticked*'))->flatten()->first() }}</p>@endif
<form method="post">@csrf @include('partials.once')<input type="hidden" name="siyahi" value="{{ $template->id }}">@include('partials.mark')<input type="hidden" name="here" value="{{ $errors->any() ? old('here', $here) : $here }}">
@foreach (App\Models\Preparation::AREAS as $area => $name)@if ($list = $rows->get($area))<section><h2>{{ $name }}</h2>
@foreach ($list as $number => $row)<label class="check"><input type="checkbox" name="ticked[]" value="{{ $number }}" @checked($again ? in_array((string) $number, (array) old('ticked'), true) : ! $row->here)><span>{{ $row->title }}@if ($row->here)<span class="hint"> (siyahıda artıq var)</span>@endif</span></label>
@endforeach
<div style="margin-top:12px">@include('partials.input', ['name' => "lines.{$area}.responsible_id", 'label' => 'Məsul şəxs', 'options' => $persons])
@include('partials.input', ['name' => "lines.{$area}.planned_on", 'label' => 'Hansı tarixə hazır olmalıdır?', 'type' => 'date', 'value' => $day, 'extra' => ['min' => today()->format('Y-m-d')], 'optional' => true, 'hint' => 'Bu sahədə iş seçilibsə, mütləq yazın.'])</div></section>@endif
@endforeach
<button class="btn wide">Siyahıya əlavə et</button></form></div>
@endsection
