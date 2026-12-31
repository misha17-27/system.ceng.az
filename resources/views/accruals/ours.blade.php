@extends('layout')
@section('title', 'Öz işçilərimiz görüb')
@section('content')
<div class="narrow"><p class="crumb"><a href="{{ route('deals.show', $deal->id) }}">{{ $deal->performer->name }}</a></p>
<h1>Öz işçilərimiz görüb</h1><p>{{ $deal->work() }}. Maaş alan öz işçilərimiz bu işin nə qədərini görüb? O həcm üçün heç bir ustaya haqq hesablanmayacaq.</p>
<p class="hint">{{ $room->text }}</p>
<form method="post" action="{{ route('deals.settle', $deal->id) }}">@csrf @include('partials.mark')<input type="hidden" name="before" value="{{ last_seen($version) === $version ? $deal->settled_quantity : old('before') }}">
@include('partials.input', ['name' => 'quantity', 'label' => "Həcm, {$deal->unit}", 'value' => $quantity, 'hint' => 'Səhv yazsanız, razılaşmanın düzəlişində “Əvvəl hesablaşılan həcm” rəqəmini azaldın.', 'extra' => ['inputmode' => 'decimal', 'autocomplete' => 'off']])
<button class="btn wide">Yadda saxla</button></form></div>
@endsection
