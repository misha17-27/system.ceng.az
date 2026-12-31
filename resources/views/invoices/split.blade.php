@extends('layout')
@section('title', 'Qiymətə montaj da daxildir')
@section('content')
@php([$item, $last, $isPosted] = [$row->item(), $row->labour, ! $invoice->isDraft()])
@php($known = $row->hasLabour() && $last->amount !== null)
<div class="narrow"><p class="crumb"><a href="{{ route('invoices.show', $invoice->id) }}">{{ $invoice->title() }}</a></p>
<h1>Qiymətə montaj da daxildir</h1>
<p>Təchizatçı materialı quraşdırma ilə birlikdə, bir qiymətə satıb? Montajın məbləğini yazın: qalanı materialın öz qiyməti olacaq.@if ($isPosted) İnvoys, onun borcu və ödənişləri dəyişmir.@endif</p>
<dl class="facts"><div><dt>Material</dt><dd><span class="code">{{ $item->code() }}</span> {{ $item->name }}</dd></div>
<div><dt>İnvoysda</dt><dd>{{ qty($row->quantity) }} {{ $item->unit }} × {{ price($row->price) }} = <strong>{{ azn($row->total()) }} AZN</strong></dd></div>
<div><dt>Nə quraşdırılıb</dt><dd>@if ($work)<span class="code">{{ $work->code() }}</span> {{ $work->name }}@if ($work->isRemoved()) <span class="partial">smetadan çıxarılıb</span>@endif
<br><a href="{{ $url }}?is=sec">Başqa iş seç</a>@else Smetada yoxdur. <a href="{{ $url }}?is=sec">Smetadan seç</a><br><span class="hint">Seçilməsə, bu montaj ustaların haqqı ilə tutuşdurulmayacaq.</span>@endif</dd></div></dl>
<form method="post" action="{{ $url }}">@csrf @include('partials.once') @include('partials.mark')
<input type="hidden" name="movqe" value="{{ $work?->ref() }}">
@include('partials.input', ['name' => 'amount', 'label' => 'Bunun nə qədəri montajdır, AZN', 'optional' => true, 'value' => $known ? box($last->amount) : '', 'hint' => 'Hələ bilmirsinizsə, boş saxlayın. Onda bütün məbləğ material sayılır.', 'extra' => ['inputmode' => 'decimal', 'autocomplete' => 'off']])
@include('partials.input', ['name' => 'quantity', 'label' => 'Nə qədər quraşdırılıb, '.($work ?? $item)->unit, 'optional' => true, 'value' => $last?->quantity === null ? '' : box($last->quantity), 'extra' => ['inputmode' => 'decimal', 'autocomplete' => 'off']])
@if ($isPosted && ($last?->amount !== null || $errors->has('reason')))@include('partials.input', ['name' => 'reason', 'label' => 'Niyə dəyişir?', 'hint' => 'Əvvəl yazılanı dəyişirsinizsə, səbəbini yazın.', 'extra' => ['maxlength' => 300]])@endif
<button class="btn wide">Yadda saxla</button></form>
@if ($row->hasLabour())<hr>@include('partials.danger', ['bag' => 'yoxdur', 'action' => route('invoices.unsplit', [$invoice->id, $row->id]), 'text' => 'Montaj yoxdur', 'question' => 'Bu qiymətdə montaj yoxdur, səhvən yazılıb? Onda bütün məbləğ yenə materialın qiyməti olacaq.', 'yes' => 'Bəli, montaj yoxdur', 'mark' => $version, 'noReason' => ! $isPosted])@endif</div>
@endsection
