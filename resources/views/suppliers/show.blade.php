@extends('layout')
@section('title', $supplier->name)
@section('content')
<p class="crumb"><a href="{{ route('suppliers') }}">Təchizatçılar</a></p>
<div class="head"><div><h1>{{ $supplier->name }}</h1><p class="hint">{{ $supplier->categories }}</p></div>@can('edit-purchases')<a class="btn quiet" href="{{ route('suppliers.edit', $supplier->id) }}">Düzəliş et</a>@endcan</div>
<div class="card"><dl style="border:0;padding:0">
@foreach (['VÖEN' => $supplier->voen, 'Əlaqə şəxsi' => $supplier->contact, 'Telefon' => $supplier->phone, 'E-poçt' => $supplier->email, 'Ünvan' => $supplier->address, 'Ödəniş müddəti' => $supplier->payment_days === null ? null : "{$supplier->payment_days} gün", 'Qeyd' => $supplier->note] as $label => $value)
<div><dt>{{ $label }}</dt><dd>@if ($value === null)<span class="hint">yazılmayıb</span>@else{{ $value }}@endif</dd></div>@endforeach</dl></div>
<section id="sifarisler"><h2>Sifarişlər</h2>
@forelse ($orders as $order)<a class="row" href="{{ route('orders.show', $order->id) }}"><strong>Sifariş № {{ $order->number }}</strong><span class="hint">{{ $order->project->title() }}, {{ $order->ordered_at?->format('d.m.Y') }}@can('see-order-prices'), {{ $order->totalText() }}@endcan</span>@include('partials.status', ['status' => $order->status, 'names' => $order::STATUSES])</a>
@empty<p class="empty">Bu təchizatçıya hələ sifariş verilməyib.</p>@endforelse
@include('partials.pages', ['list' => $orders])</section>
<section id="qebullar"><h2>Qəbullar</h2>
@forelse ($receipts as $receipt)<a class="row" href="{{ route('receipts.show', $receipt->id) }}"><strong>{{ $receipt->title() }}</strong><span class="hint">{{ $receipt->project->title() }}, {{ $receipt->received_on->format('d.m.Y') }}</span><b>{{ $receipt->lines_count }} material</b></a>
@empty<p class="empty">Bu təchizatçıdan hələ material qəbul edilməyib.</p>@endforelse
@include('partials.pages', ['list' => $receipts])</section>
@endsection
