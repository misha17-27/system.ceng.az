@extends('layout')
@section('title', $deal->machine_id && $deal->kind !== 'fixed' ? 'Yaddan çıxan vaxt' : 'Haqqı hesabla')
@section('content')
@php([$sees, $isVolume, $isTime] = [auth()->user()->seesWages(), $deal->kind === 'volume', $deal->machine_id && $deal->kind !== 'fixed'])
<div class="narrow"><p class="crumb"><a href="{{ route('deals.show', $deal->id) }}">{{ $deal->machine_id ? $deal->machine->title() : $deal->performer->name }}</a></p>
<h1>{{ $isTime ? 'Yaddan çıxan vaxt' : 'Haqqı hesabla' }}</h1><p>{{ $deal->said() }}. {{ $deal->kindName() }}, {{ $deal->days() }}.</p>
@if ($room)<p class="hint">{{ $room->text }}</p>@endif
@if ($sees)<p class="hint">@forelse ($deal->rates as $rate){{ $deal->per() }}: {{ price($rate->price) }} AZN @if ($deal->rates->count() > 1), {{ $rate->starts_on->format('d.m.Y') }} tarixindən @endif @unless ($loop->last)<br>@endunless @empty Qiymət hələ yazılmayıb: {{ $deal->machine_id ? 'vaxt' : 'həcm' }} sayılacaq, məbləğ isə “məlum deyil” olacaq.@endforelse</p>@endif
<form method="post" action="{{ route('accruals.create', $deal->id) }}">@csrf @include('partials.once')<input type="hidden" name="way" value="{{ App\Support\Labour\Accruing::way($deal) }}">
@if ($isVolume)@include('partials.input', ['name' => 'quantity', 'label' => "Neçə {$deal->unit} hesablansın?", 'value' => $quantity, 'hint' => "Ən çox {$most}.", 'extra' => ['inputmode' => 'decimal', 'autocomplete' => 'off']])
@elseif ($isTime)@include('partials.input', ['name' => 'quantity', 'label' => $deal::TIMES[$deal->kind], 'hint' => $deal->kind === 'shift' ? 'Yarım gün üçün 0,5 yazın.' : null, 'extra' => ['inputmode' => $deal->kind === 'trip' ? 'numeric' : 'decimal', 'autocomplete' => 'off']])
@else<p class="note">Bütün iş bir dəfəyə hesablanacaq.</p>@endif
@include('partials.input', ['name' => 'day', 'label' => match (true) { $isTime => 'Hansı gün işləyib?', $isVolume => 'İş hansı gün görülüb?', default => 'İş hansı gün bitib?' }, 'type' => 'date', 'value' => $day->format('Y-m-d'), 'extra' => ['max' => today()->format('Y-m-d')], 'hint' => match (true) { $isTime => 'Yalnız bir gün. Hesabatda yazılan vaxtı burada təkrar yazmayın.', $isVolume => 'Qiymət bu günə görə götürülür.', default => null }])
@include('partials.input', ['name' => 'note', 'label' => 'Qeyd', 'optional' => true, 'extra' => ['maxlength' => 300], 'hint' => 'Bunu qiymətləri görməyənlər də oxuyur, ona görə məbləğ yazmayın.'])
@if ($waits)<p class="hint">Şirkət rəhbəri təsdiqləyəndən sonra sayılacaq.</p>@endif
<button class="btn wide">{{ $isTime ? 'Yaz' : 'Hesabla' }}</button></form></div>
@endsection
