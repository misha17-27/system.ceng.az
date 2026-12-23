@extends('layout')
@section('title', 'Yeni xərc')
@section('content')
<div class="narrow"><p class="crumb"><a href="{{ route('expenses') }}">Əlavə xərclər</a></p><h1>Yeni xərc</h1><p>{{ $project->title() }}</p>
<form method="post" enctype="multipart/form-data" action="{{ route('expenses.create') }}">@csrf @include('partials.once')<input type="hidden" name="project_id" value="{{ $project->id }}"><input type="hidden" name="estimate_line_id" value="{{ $line?->id }}">
<p class="field">@if ($line)Smetanın sətri: <span class="code">{{ $line->code() }}</span> {{ $line->name }}. <a href="{{ route('expenses.line', $project->id) }}">Dəyiş</a> <a href="{{ route('expenses.create', ['layihe' => $project->id]) }}">Çıxar</a>@else<a href="{{ route('expenses.line', $project->id) }}">Smetanın sətrini seç</a> <span class="hint">istəyə bağlı</span>@endif</p>
@error('estimate_line_id')<p class="note error" role="alert">{{ $message }}</p>@enderror
@include('partials.input', ['name' => 'category_id', 'label' => 'Nə üçün?', 'options' => ['' => 'Seçin'] + $categories->all()])
@include('partials.input', ['name' => 'payee', 'label' => 'Kimə?', 'hint' => 'Usta, briqada və ya şirkət', 'extra' => ['maxlength' => 200]])
@include('partials.input', ['name' => 'amount', 'label' => 'Məbləğ, AZN', 'extra' => ['inputmode' => 'decimal', 'autocomplete' => 'off']])
@include('partials.input', ['name' => 'spent_on', 'label' => 'Tarix', 'type' => 'date', 'value' => today()->format('Y-m-d'), 'extra' => ['max' => today()->format('Y-m-d')]])
@include('partials.input', ['name' => 'account_id', 'label' => 'Hansı hesabdan ödənilib?', 'options' => ['' => 'Hələ ödənilməyib'] + $accounts, 'hint' => $accounts ? null : 'Ödənişi yazmaq üçün “Kassa və bank” bölməsində hesab açın.'])
@include('partials.input', ['name' => 'photo', 'label' => 'Sənədin fotosu', 'type' => 'file', 'optional' => true, 'hint' => 'JPG, PNG və ya PDF, 10 MB-a qədər.', 'extra' => ['accept' => 'image/jpeg,image/png,application/pdf']])
<button class="btn wide">Xərci yaz</button></form></div>
@endsection
