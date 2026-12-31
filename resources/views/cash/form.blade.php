@extends('layout')
@section('title', App\Models\MoneyOperation::KINDS[$kind])
@section('content')
@php($list = ['' => 'Seçin'] + $accounts)
@php($only = count($accounts) === 1 ? array_key_first($accounts) : '')
<div class="narrow"><p class="crumb"><a href="{{ route('cash') }}">Kassa və bank</a></p><h1>{{ App\Models\MoneyOperation::KINDS[$kind] }}</h1>
<p>{{ ['customer_income' => 'Sifarişçinin layihə üçün ödədiyi pul.', 'customer_refund' => 'Sifarişçiyə geri verdiyimiz pul: müqavilə azalıb və ya artıq ödənilib. Bu, xərc deyil.', 'supplier_refund' => 'Təchizatçının bizə qaytardığı pul: geri verilən materiala görə və ya artıq ödənilibsə.', 'transfer' => 'Pul bir hesabdan başqasına keçir. Bu, nə xərcdir, nə də gəlir.', 'correction' => 'Hesabdakı pul proqramdakı qalıqdan fərqlidirsə, fərqi yazın.'][$kind] }}</p>
<form method="post" action="{{ route('cash.create', $form) }}" @if ($kind === 'customer_income') enctype="multipart/form-data" @endif>@csrf @include('partials.once')
@if ($kind === 'customer_income')
@include('partials.input', ['name' => 'project_id', 'label' => 'Hansı layihə üçün?', 'value' => count($projects) === 1 ? array_key_first($projects) : '', 'options' => ['' => 'Seçin'] + $projects])
@include('partials.input', ['name' => 'purpose', 'label' => 'Bu nə ödənişidir?', 'options' => ['' => 'Seçin'] + App\Models\MoneyOperation::INCOMES])
@include('partials.input', ['name' => 'to_account_id', 'label' => 'Hansı hesaba gəlib?', 'value' => $only, 'options' => $list])
@elseif ($kind === 'customer_refund')
@include('partials.input', ['name' => 'project_id', 'label' => 'Hansı layihənin pulu?', 'value' => count($projects) === 1 ? array_key_first($projects) : '', 'options' => ['' => 'Seçin'] + $projects])
@include('partials.input', ['name' => 'from_account_id', 'label' => 'Hansı hesabdan?', 'value' => $only, 'options' => $list])
@elseif ($kind === 'supplier_refund')
@include('partials.input', ['name' => 'advance', 'label' => 'Pulu kim qaytarıb?', 'options' => ['' => 'Seçin'] + $advances, 'hint' => 'Burada yalnız avansı olan təchizatçılar var. Material geri verilibsə, əvvəlcə anbarda onun qaytarılması yazılmalıdır.'])
@include('partials.input', ['name' => 'to_account_id', 'label' => 'Hansı hesaba gəlib?', 'value' => $only, 'options' => $list])
@elseif ($kind === 'transfer')
@include('partials.input', ['name' => 'from_account_id', 'label' => 'Hansı hesabdan?', 'options' => $list])
@include('partials.input', ['name' => 'to_account_id', 'label' => 'Hansı hesaba?', 'options' => $list])
@else
@include('partials.input', ['name' => 'account_id', 'label' => 'Hansı hesab?', 'value' => $only, 'options' => $list])
@include('partials.input', ['name' => 'direction', 'label' => 'Hesabda əslində pul', 'options' => ['' => 'Seçin', 'up' => 'çoxdur, qalığı artır', 'down' => 'azdır, qalığı azalt']])
@endif
@include('partials.input', ['name' => 'amount', 'label' => $kind === 'correction' ? 'Fərq, AZN' : 'Məbləğ, AZN', 'extra' => ['inputmode' => 'decimal', 'autocomplete' => 'off']])
@include('partials.input', ['name' => 'happened_on', 'label' => 'Tarix', 'type' => 'date', 'value' => today()->format('Y-m-d'), 'extra' => ['max' => today()->format('Y-m-d')]])
@if (in_array($kind, ['correction', 'customer_refund'], true))@include('partials.input', ['name' => 'reason', 'label' => 'Səbəb', 'extra' => ['maxlength' => 300]])@endif
@if ($kind !== 'correction')@include('partials.input', ['name' => 'document', 'label' => 'Sənədin nömrəsi', 'optional' => true, 'extra' => ['maxlength' => 100]])@endif
@includeWhen($kind === 'customer_income', 'payments.paper')
<button class="btn wide">Yadda saxla</button></form></div>
@endsection
