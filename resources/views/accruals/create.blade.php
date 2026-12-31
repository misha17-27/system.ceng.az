@extends('layout')
@section('title', 'Haqqı hesabla')
@section('content')
@php([$sees, $isVolume] = [auth()->user()->seesWages(), $deal->kind === 'volume'])
<div class="narrow"><p class="crumb"><a href="{{ route('deals.show', $deal->id) }}">{{ $deal->performer->name }}</a></p>
<h1>Haqqı hesabla</h1><p>{{ $deal->said() }}. {{ $deal->kindName() }}, {{ $deal->days() }}.</p>
@if ($room)<p class="hint">{{ $room->text }}</p>@endif
@if ($sees)<p class="hint">@forelse ($deal->rates as $rate){{ $deal->per() }}: {{ price($rate->price) }} AZN @if ($deal->rates->count() > 1), {{ $rate->starts_on->format('d.m.Y') }} tarixindən @endif @unless ($loop->last)<br>@endunless @empty Qiymət hələ yazılmayıb: həcm sayılacaq, məbləğ isə “məlum deyil” olacaq.@endforelse</p>@endif
<form method="post" action="{{ route('accruals.create', $deal->id) }}">@csrf @include('partials.once')
@if ($isVolume)@include('partials.input', ['name' => 'quantity', 'label' => "Neçə {$deal->unit} hesablansın?", 'value' => $quantity, 'hint' => "Ən çox {$most}.", 'extra' => ['inputmode' => 'decimal', 'autocomplete' => 'off']])
@else<p class="note">Bütün iş bir dəfəyə hesablanacaq.</p>@endif
@include('partials.input', ['name' => 'day', 'label' => $isVolume ? 'İş hansı gün görülüb?' : 'İş hansı gün bitib?', 'type' => 'date', 'value' => $day->format('Y-m-d'), 'extra' => ['max' => today()->format('Y-m-d')], 'hint' => $isVolume ? 'Qiymət bu günə görə götürülür.' : null])
@include('partials.input', ['name' => 'note', 'label' => 'Qeyd', 'optional' => true, 'extra' => ['maxlength' => 500], 'hint' => 'Bunu qiymətləri görməyənlər də oxuyur, ona görə məbləğ yazmayın.'])
@if ($waits)<p class="hint">Şirkət rəhbəri təsdiqləyəndən sonra sayılacaq.</p>@endif
<button class="btn wide">Hesabla</button></form></div>
@endsection
