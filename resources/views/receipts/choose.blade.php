@extends('layout')
@section('title', 'Yeni qəbul')
@section('content')
<p class="crumb"><a href="{{ route('stock', $project->id) }}">{{ $project->title() }}, anbar</a></p><h1>Nə gəlib?</h1>
<section style="margin-top:16px"><h2>Sifariş üzrə material</h2>
@forelse ($orders as $order)<a class="row" href="{{ route('receipts.create', [$project->id, 'sifaris' => $order->id]) }}"><strong>Sifariş № {{ $order->number }}, {{ $order->supplier->name }}</strong><span class="hint">{{ $order->lines_count }} material{{ $order->expected_on ? ', gözlənilir: '.$order->expected_on->format('d.m.Y') : '' }}</span>@include('partials.status', ['status' => $order->status, 'names' => $order::STATUSES])</a>
@empty<p class="empty">Gözlənilən sifariş yoxdur.</p>@endforelse</section>
<section><h2>Sifarişsiz material</h2><div class="actions"><a class="btn quiet" href="{{ route('receipts.create', [$project->id, 'menbe' => 'company']) }}">Şirkət alıb</a><a class="btn quiet" href="{{ route('receipts.create', [$project->id, 'menbe' => 'customer']) }}">Sifarişçi verib</a></div></section>
@endsection
