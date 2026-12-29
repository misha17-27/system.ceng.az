@extends('layout')
@section('title', $title)
@section('content')
<div class="narrow"><p class="crumb"><a href="{{ route('stock.item', [$project->id, $item->ref()]) }}">{{ $item->code() }} {{ $item->name }}</a></p><h1>{{ $title }}</h1>
@foreach ($owners as $owner => $name)<p>{{ count($owners) > 1 || $owner === 'customer' ? $name : $item->name }}: @foreach ($places as $place){{ $place === 'stock' ? 'anbarda' : 'sahədə' }} <strong>{{ qty($stock->at($place, $owner)) }} {{ $item->unit }}</strong>{{ $loop->last ? '.' : ', ' }}@endforeach</p>@endforeach
<form method="post">@csrf @include('partials.once')
@if (count($owners) > 1)@include('partials.input', ['name' => 'owner', 'label' => 'Kimin materialı?', 'options' => ['company' => 'Şirkətin', 'customer' => 'Sifarişçinin']])
@else<input type="hidden" name="owner" value="{{ array_key_first($owners) }}">@endif
@if (count($places) > 1)@include('partials.input', ['name' => 'place', 'label' => 'Haradan silinir?', 'options' => ['stock' => 'Anbardan', 'site' => 'Sahədən']])@endif
@if ($kind === 'supplier_return')@include('partials.input', ['name' => 'receipt_line_id', 'label' => 'Hansı qəbuldan?', 'options' => $sources->mapWithKeys(fn ($line) => [$line->id => "{$line->receipt->received_on->format('d.m.Y')}: ".qty($line->left)." {$item->unit}".($line->orderLine ? ", sifariş № {$line->orderLine->order->number}" : '').($line->receipt->waybill_number ? ", qaimə {$line->receipt->waybill_number}" : '').", {$line->receipt->supplier?->name}"])->all()])@endif
@include('partials.input', ['name' => 'quantity', 'label' => "Miqdar, {$item->unit}", 'extra' => ['inputmode' => 'decimal', 'autocomplete' => 'off']])
@if ($kind !== 'write_off')
@include('partials.input', ['name' => 'given_by', 'label' => 'Kim verdi?', 'value' => $kind === 'return' ? '' : auth()->user()->full_name, 'extra' => ['list' => 'people', 'maxlength' => 150]])
@include('partials.input', ['name' => 'taken_by', 'label' => 'Kim aldı?', 'value' => $kind === 'return' ? auth()->user()->full_name : '', 'optional' => $kind === 'supplier_return', 'extra' => ['list' => 'people', 'maxlength' => 150]])
<datalist id="people">@foreach ($people as $name)<option value="{{ $name }}"></option>@endforeach</datalist>@endif
@include('partials.input', ['name' => 'reason', 'label' => 'Səbəb', 'optional' => in_array($kind, ['issue', 'return'], true), 'extra' => ['maxlength' => 300]])
@include('partials.input', ['name' => 'happened_on', 'label' => 'Tarix', 'type' => 'date', 'value' => today()->format('Y-m-d'), 'extra' => ['max' => today()->format('Y-m-d')]])
@if ($kind === 'write_off')<div class="field @error('sure') bad @enderror"><label class="check"><input type="checkbox" name="sure" value="1" required> <span>Bəli, bu material silinsin</span></label>@error('sure')<p class="wrong" role="alert">{{ $message }}</p>@enderror</div>@endif
<button class="btn wide {{ $kind === 'write_off' ? 'bad' : '' }}">{{ $kind === 'write_off' ? 'Materialı sil' : $title }}</button></form></div>
@endsection
