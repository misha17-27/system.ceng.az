@extends('layout')
@php($new = ! $line->exists)
@section('title', $new ? 'Yeni mövqe' : $line->code())
@section('content')
<div class="narrow"><p class="crumb"><a href="{{ route('estimates.show', $estimate->id) }}">Smeta {{ $estimate->number }}</a></p><h1>{{ $new ? 'Yeni mövqe' : $line->code() }}</h1><p class="hint">{{ $project->title() }}</p>
<form method="post" action="{{ $new ? route('estimates.line', $estimate->id) : route('estimates.line.edit', [$estimate->id, $line->id]) }}">@csrf @unless ($new) @method('put')<input type="hidden" name="version" value="{{ $version }}">@endunless
@include('partials.input', ['name' => 'name', 'label' => 'İşin və ya materialın adı', 'value' => $line->name, 'extra' => ['maxlength' => 300, 'placeholder' => 'Məsələn: Dam örtüyü']])
@include('partials.input', ['name' => 'spec', 'label' => 'Marka, xüsusiyyət', 'value' => $line->spec, 'optional' => true, 'extra' => ['maxlength' => 300]])
@include('partials.input', ['name' => 'kind', 'label' => 'Növ', 'value' => $line->kind, 'options' => App\Models\EstimateLine::KINDS])
@include('partials.input', ['name' => 'site_id', 'label' => 'Bina', 'value' => $line->site_id, 'options' => $sites->mapWithKeys(fn ($site) => [$site->id => "{$site->code} {$site->name}"])->all(), 'hint' => 'Bina siyahıda yoxdursa, onu tenderin səhifəsində layihə rəhbəri əlavə edir.'])
@include('partials.input', ['name' => 'section', 'label' => 'Bölmə', 'value' => $line->section, 'extra' => ['maxlength' => 200, 'placeholder' => 'Məsələn: Dam işləri']])
@include('partials.input', ['name' => 'unit', 'label' => 'Vahid', 'value' => $line->unit, 'extra' => ['maxlength' => 20, 'placeholder' => 'm², m³, ədəd']])
@include('partials.input', ['name' => 'quantity', 'label' => 'Miqdar', 'value' => box($line->quantity), 'extra' => ['inputmode' => 'decimal', 'autocomplete' => 'off']])
@include('partials.input', ['name' => 'note', 'label' => 'Qeyd', 'value' => $line->note, 'optional' => true, 'extra' => ['maxlength' => 300], 'hint' => 'Bu qeydi yalnız alış qiymətlərini görən əməkdaşlar oxuyur.'])
<h2 style="margin-top:32px">1 vahidin qiyməti, AZN</h2><p class="hint">Qiymət məlum deyilsə, xananı boş saxlayın. Sıfır yazsanız, pulsuz sayılacaq.</p>
@include('partials.input', ['name' => 'purchase_price', 'label' => 'Alış', 'value' => box($line->purchase_price), 'optional' => true, 'extra' => ['inputmode' => 'decimal', 'autocomplete' => 'off']])
@include('partials.input', ['name' => 'labor_price', 'label' => 'İşçilik', 'value' => box($line->labor_price), 'optional' => true, 'extra' => ['inputmode' => 'decimal', 'autocomplete' => 'off']])
@if ($offer)<p>{{ $offer->isApproved() ? 'Satış qiymətini təklifin növbəti versiyasında yazacaqsınız. Son versiya:' : 'Satış qiyməti təklifdə yazılır:' }} <a href="{{ route('offers.show', $offer->id) }}">{{ $offer->title() }}</a></p>
@else @include('partials.input', ['name' => 'sale_price', 'label' => 'Satış', 'value' => box($line->sale_price), 'optional' => true, 'extra' => ['inputmode' => 'decimal', 'autocomplete' => 'off'], 'hint' => 'Sonra qiymət təklifində də yazmaq və ya hesablamaq olar.'])@endif
<div class="actions"><button class="btn">{{ $new ? 'Əlavə et' : 'Yadda saxla' }}</button><a class="btn quiet" href="{{ route('estimates.show', $estimate->id) }}">Geri</a></div></form>
@unless ($new)<hr>@include('partials.danger', ['bag' => 'sil', 'action' => route('estimates.line.edit', [$estimate->id, $line->id]), 'text' => 'Sətri sil', 'question' => 'Bu mövqe smetadan silinəcək.', 'yes' => 'Bəli, sil', 'deletes' => true])@endunless</div>
@endsection
