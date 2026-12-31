@extends('layout')
@section('title', $row->exists ? 'Yeni mövqeni düzəlt' : 'Yeni mövqe')
@section('content')
{{-- A line that the estimate does not have. With "material" it is made of a material that was bought outside the estimate: its building and its unit are known already. --}}
<div class="narrow"><p class="crumb"><a href="{{ route('changes.show', $change->id) }}">{{ $change->title() }}</a></p>
<h1>{{ $row->exists ? 'Yeni mövqeni düzəlt' : 'Yeni mövqe' }}</h1>
@if ($material)<p class="note">Bu, smetadan kənar materialdır: <span class="code">{{ $material->code() }}</span> {{ $material->name }}. Təsdiqdən sonra smetanın mövqeyi olacaq, alınan və sifariş edilən hissə də ona yazılacaq.</p>
@else<p>Smetada olmayan işi və ya materialı yazın. Mövqe nömrəsini təsdiqdən sonra sistem özü verəcək.</p>@endif
<form method="post" action="{{ $action }}">@csrf @if ($row->exists)@include('partials.mark')@else @include('partials.once')@endif

@include('partials.input', ['name' => 'name', 'label' => 'İşin və ya materialın adı', 'value' => $row->name, 'extra' => ['maxlength' => 300, 'placeholder' => 'Məsələn: Pəncərə altlığı']])
@include('partials.input', ['name' => 'spec', 'label' => 'Marka, xüsusiyyət', 'value' => $row->spec, 'optional' => true, 'extra' => ['maxlength' => 300]])
@include('partials.input', ['name' => 'kind', 'label' => 'Növ', 'value' => $row->kind, 'options' => $material ? Arr::except(App\Models\EstimateLine::KINDS, 'work') : App\Models\EstimateLine::KINDS])
@if ($material)<dl class="facts"><div><dt>Bina</dt><dd>{{ $material->site->code }} {{ $material->site->name }}</dd></div><div><dt>Vahid</dt><dd>{{ $material->unit }}</dd></div></dl>
@else @include('partials.input', ['name' => 'site_id', 'label' => 'Bina', 'value' => $row->site_id, 'options' => ($sites->count() > 1 ? ['' => 'Seçin'] : []) + $sites->mapWithKeys(fn ($site) => [$site->id => "{$site->code} {$site->name}"])->all()])@endif
@if ($estimates->count() > 1)@include('partials.input', ['name' => 'estimate_id', 'label' => 'Hansı smetaya?', 'value' => $row->estimate_id, 'options' => $estimates->mapWithKeys(fn ($estimate) => [$estimate->id => "Smeta {$estimate->number}"])->all()])@endif
@include('partials.input', ['name' => 'section', 'label' => 'Bölmə', 'value' => $row->section, 'extra' => ['maxlength' => 200, 'list' => 'sections', 'autocomplete' => 'off', 'placeholder' => 'Məsələn: Dam işləri'], 'hint' => 'Smetadakı bölmələrdən birini seçin və ya yenisini yazın.'])
<datalist id="sections">@foreach ($sections as $section)<option value="{{ $section }}"></option>@endforeach</datalist>
@unless ($material)@include('partials.input', ['name' => 'unit', 'label' => 'Vahid', 'value' => $row->unit, 'extra' => ['maxlength' => 20, 'placeholder' => 'm², m³, ədəd']])@endunless
@include('partials.input', ['name' => 'quantity', 'label' => 'Həcm'.($material ? ", {$material->unit}" : ''), 'value' => box($row->quantity), 'extra' => ['inputmode' => 'decimal', 'autocomplete' => 'off']])
@include('partials.input', ['name' => 'price', 'label' => 'Satış qiyməti, 1 '.($material ? $material->unit : 'vahid').' üçün AZN', 'value' => box($row->sale_price), 'extra' => ['inputmode' => 'decimal', 'autocomplete' => 'off'], 'hint' => 'Sifarişçi bunun üçün pul vermirsə, 0 yazın.'])
@if (auth()->user()->seesCosts())<h2 style="margin-top:32px">Bizim xərcimiz, 1 vahid üçün</h2><p class="hint">Qiymət məlum deyilsə, xananı boş saxlayın. Sıfır yazsanız, pulsuz sayılacaq.</p>
@include('partials.input', ['name' => 'purchase_price', 'label' => 'Alış, AZN', 'value' => box($row->purchase_price), 'optional' => true, 'extra' => ['inputmode' => 'decimal', 'autocomplete' => 'off']])
@include('partials.input', ['name' => 'labor_price', 'label' => 'İşçilik, AZN', 'value' => box($row->labor_price), 'optional' => true, 'extra' => ['inputmode' => 'decimal', 'autocomplete' => 'off']])
@include('partials.input', ['name' => 'note', 'label' => 'Qeyd', 'value' => $row->note, 'optional' => true, 'extra' => ['maxlength' => 300], 'hint' => 'Bu qeydi yalnız alış qiymətlərini görən əməkdaşlar oxuyur.'])@endif
<div class="actions"><button class="btn">{{ $row->exists ? 'Yadda saxla' : 'Əlavə et' }}</button><a class="btn quiet" href="{{ route('changes.show', $change->id) }}">Geri</a></div></form>
@if ($row->exists)<hr>@include('partials.danger', ['bag' => 'sil', 'action' => route('changes.line.drop', [$change->id, $row->id]), 'text' => 'Sorğudan sil', 'question' => 'Bu mövqe sorğudan silinəcək. Smeta dəyişmir.', 'yes' => 'Bəli, sil', 'deletes' => true])@endif</div>
@endsection
