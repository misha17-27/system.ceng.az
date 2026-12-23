@extends('layout')
@section('title', 'Xərcin ödənişi')
@section('content')
<div class="narrow"><p class="crumb"><a href="{{ route('expenses.show', $expense->id) }}">{{ $expense->title() }}</a></p><h1>{{ $expense->category->name }}, {{ $expense->payee }}</h1>
<dl class="sums small"><div><dt>Məbləğ</dt><dd>{{ azn($expense->amount) }} AZN</dd></div><div><dt>Borc</dt><dd>{{ azn($left) }} AZN</dd></div></dl>
@if (! $accounts)<p class="note warning">Ödəniş yazmaq üçün əvvəlcə kassa və ya bank hesabı açın.</p><a class="btn wide" href="{{ route('cash.account') }}">Hesab aç</a>@else
<form method="post" action="{{ route('expenses.pay', $expense->id) }}">@csrf @include('partials.once')
@include('partials.input', ['name' => 'amount', 'label' => 'Nə qədər ödənilib, AZN?', 'value' => str_replace("\u{00A0}", '', azn($left)), 'extra' => ['inputmode' => 'decimal', 'autocomplete' => 'off']])
@include('partials.input', ['name' => 'happened_on', 'label' => 'Nə vaxt ödənilib?', 'type' => 'date', 'value' => today()->format('Y-m-d'), 'extra' => ['max' => today()->format('Y-m-d')]])
@include('partials.input', ['name' => 'account_id', 'label' => 'Hansı hesabdan?', 'value' => count($accounts) === 1 ? array_key_first($accounts) : '', 'options' => ['' => 'Seçin'] + $accounts])
@include('partials.input', ['name' => 'document', 'label' => 'Sənədin nömrəsi', 'optional' => true, 'extra' => ['maxlength' => 100]])
<button class="btn wide">Ödənişi yaz</button></form>@endif</div>
@endsection
