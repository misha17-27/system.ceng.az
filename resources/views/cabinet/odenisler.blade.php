@extends('layout')
@section('title', $title)
@section('content')
@include('cabinet.part')
<dl class="sums">@if ($settled->now !== null)<div><dt>Müqavilə, {{ $contract->vat }}</dt><dd>{{ azn($settled->now) }} AZN</dd></div>@endif
<div><dt>Ödənilib</dt><dd>{{ azn($settled->came) }} AZN</dd></div>
@if ($settled->now !== null)<div><dt>{{ $settled->extra->isPositive() ? 'Artıq ödəniş' : 'Müqavilə üzrə qalan məbləğ' }}</dt><dd>{{ azn($settled->extra->isPositive() ? $settled->extra : $settled->rest) }} AZN</dd></div>@endif</dl>
@forelse ($money as $one)<div class="row"><strong>{{ $one->kind === 'customer_income' ? 'Ödəniş' : 'Sizə qaytarılıb' }}</strong><span class="hint">{{ $one->happened_on->format('d.m.Y') }}{{ $one->document ? ", sənəd № {$one->document}" : '' }}</span><b>{{ $one->kind === 'customer_income' ? '' : '−' }}{{ azn($one->amount) }} AZN</b></div>
@empty<p class="empty">Hələ ödəniş yoxdur.</p>@endforelse
@endsection
