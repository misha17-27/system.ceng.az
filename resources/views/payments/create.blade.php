@extends('layout')
@section('title', 'Təchizatçıya ödəniş')
@section('content')
@php($plain = fn ($sum) => str_replace("\u{00A0}", '', azn($sum)))
<div class="narrow"><p class="crumb"><a href="{{ route('payments.create') }}">Başqa təchizatçı seç</a></p><h1>{{ $supplier->name }}</h1>
<dl class="sums small"><div><dt>Borc</dt><dd>{{ azn($debt) }} AZN</dd></div>@if ($advance->isPositive())<div><dt>Avans</dt><dd>{{ azn($advance) }} AZN</dd></div>@endif</dl>
@if (! $accounts)<p class="note warning">Ödəniş yazmaq üçün əvvəlcə kassa və ya bank hesabı açın.</p><a class="btn wide" href="{{ route('cash.account') }}">Hesab aç</a>@else
<form method="post" action="{{ route('payments.create') }}">@csrf @include('partials.once')<input type="hidden" name="supplier_id" value="{{ $supplier->id }}">
@include('partials.input', ['name' => 'amount', 'label' => 'Nə qədər ödənilib, AZN?', 'value' => $chosen->isEmpty() ? '' : $plain(App\Support\Money\Debts::sum($chosen)), 'extra' => ['inputmode' => 'decimal', 'autocomplete' => 'off']])
@include('partials.input', ['name' => 'happened_on', 'label' => 'Nə vaxt ödənilib?', 'type' => 'date', 'value' => today()->format('Y-m-d'), 'extra' => ['max' => today()->format('Y-m-d')]])
@include('partials.input', ['name' => 'account_id', 'label' => 'Hansı hesabdan?', 'value' => count($accounts) === 1 ? array_key_first($accounts) : '', 'options' => ['' => 'Seçin'] + $accounts])
@include('partials.input', ['name' => 'document', 'label' => 'Sənədin nömrəsi', 'optional' => true, 'hint' => 'Məsələn: ödəniş tapşırığı № 12', 'extra' => ['maxlength' => 100]])
@if ($open->isNotEmpty())<fieldset style="margin-bottom:18px"><legend>Hansı invoyslar üçün?</legend><p class="hint">Xanaları boş saxlasanız, ödəniş ən köhnə invoysdan başlayaraq bölünəcək.</p>
@foreach ($open as $key => $left)@php([$id, $project] = explode('-', $key))
@include('partials.cell', ['key' => "rows.{$key}", 'label' => "{$invoices[$id]->title()}, {$invoices[$id]->dated_on->format('d.m.Y')}, {$projects->find($project)->title()}. Qalıb: ".azn($left).' AZN', 'value' => $chosen->has($key) ? $plain($left) : ''])
@endforeach</fieldset>@endif
@if ($open->isEmpty() || $errors->has('advance_project_id') || old('advance_project_id'))
@include('partials.input', ['name' => 'advance_project_id', 'label' => 'Avans hansı layihə üçündür?', 'value' => $projects->count() === 1 ? $projects->first()->id : '', 'options' => ['' => 'Seçin'] + $projects->reject->isClosed()->mapWithKeys(fn ($project) => [$project->id => $project->title()])->all(), 'hint' => 'Avans invoysa aid olmayan puldur. Növbəti invoys yazılanda ondan çıxılacaq.'])@endif
<button class="btn wide">Ödənişi yaz</button></form>@endif</div>
@endsection
