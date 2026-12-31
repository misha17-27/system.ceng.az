@extends('layout')
@section('title', $supplier->name)
@section('content')
<p class="crumb"><a href="{{ route('suppliers') }}">Təchizatçılar</a></p>
<div class="head"><div><h1>{{ $supplier->name }}</h1><p class="hint">{{ $supplier->categories }}</p></div>@can('edit-purchases')<a class="btn quiet" href="{{ route('suppliers.edit', $supplier->id) }}">Düzəliş et</a>@endcan</div>
<div class="card"><dl style="border:0;padding:0">
@foreach (['VÖEN' => $supplier->voen, 'Əlaqə şəxsi' => $supplier->contact, 'Telefon' => $supplier->phone, 'E-poçt' => $supplier->email, 'Ünvan' => $supplier->address, 'Ödəniş müddəti' => $supplier->payment_days === null ? null : "{$supplier->payment_days} gün", 'Qeyd' => $supplier->note] as $label => $value)
<div><dt>{{ $label }}</dt><dd>@if ($value === null)<span class="hint">yazılmayıb</span>@else{{ $value }}@endif</dd></div>@endforeach</dl></div>
@can('see-money')
<section id="hesablasma"><div class="head"><h2>Hesablaşma</h2>@if ($debts->isNotEmpty() && auth()->user()->seesStatements())<a class="btn quiet" href="{{ route('summary.statement', ['kim' => "t{$supplier->id}"]) }}">Hesablaşma çıxarışı</a>@endif</div>
@if ($debts->isNotEmpty())
<table class="grid"><thead><tr><th>Layihə</th><th class="n">İnvoyslar, AZN</th><th class="n">Qaytarılan material</th><th class="n">Ödənilib</th><th class="n">Borc</th><th class="n">Avans</th></tr></thead><tbody>
@php($all = fn (callable $of) => App\Support\Money\Debts::sum($debts->map($of)))@php($over = $all(fn ($debt) => $debt->overdue($late)))
@foreach ($debts as $title => $debt)<tr><td class="what"><strong>{{ $title }}</strong></td><td class="n" data-l="İnvoyslar, AZN">{{ azn($debt->invoiced) }}</td><td class="n" data-l="Qaytarılan material">{{ azn($debt->returned) }}</td><td class="n" data-l="Ödənilib">{{ azn($debt->paid) }}</td><td class="n" data-l="Borc"><span><strong>{{ azn($debt->debt()) }}</strong>@if ($debt->overdue($late)->isPositive())<br><span class="loss">vaxtı keçib: {{ azn($debt->overdue($late)) }}</span>@endif</span></td><td class="n" data-l="Avans">{{ azn($debt->advance) }}</td></tr>@endforeach
@if ($debts->count() > 1)<tr><td class="what"><strong>Cəmi</strong></td><td class="n" data-l="İnvoyslar, AZN">{{ azn($all(fn ($debt) => $debt->invoiced)) }}</td><td class="n" data-l="Qaytarılan material">{{ azn($all(fn ($debt) => $debt->returned)) }}</td><td class="n" data-l="Ödənilib">{{ azn($all(fn ($debt) => $debt->paid)) }}</td><td class="n" data-l="Borc"><span><strong>{{ azn($all(fn ($debt) => $debt->debt())) }}</strong>@if ($over->isPositive())<br><span class="loss">vaxtı keçib: {{ azn($over) }}</span>@endif</span></td><td class="n" data-l="Avans">{{ azn($all(fn ($debt) => $debt->advance)) }}</td></tr>@endif</tbody></table>
@elsecan('see-order-prices')<p class="empty">{{ $payments->isEmpty() ? 'Bu təchizatçı ilə hələ hesablaşma yoxdur.' : 'Bu təchizatçıya borc yoxdur, avans da qalmayıb.' }}</p>
@else<p class="hint">Məbləğlər sizə açıq deyil.</p>@endif
@can('edit-money')<div class="actions" style="margin-top:14px"><a class="btn" href="{{ route('payments.create', ['techizatci' => $supplier->id]) }}">Ödəniş yaz</a><a class="btn quiet" href="{{ route('invoices.create', ['techizatci' => $supplier->id]) }}">Yeni invoys</a></div>@endcan</section>
<section id="invoyslar"><h2>İnvoyslar</h2>@include('invoices.rows', ['empty' => 'Bu təchizatçının hələ invoysu yoxdur.'])
@include('partials.pages', ['list' => $invoices])</section>
<section id="odenisler"><h2>Ödənişlər</h2>@include('payments.rows', ['empty' => 'Bu təchizatçıya hələ ödəniş edilməyib.'])
@foreach ($refunds as $refund)<div class="row"><strong>{{ $refund->title() }}</strong><span class="hint">{{ collect([$refund->happened_on->format('d.m.Y'), $refund->allocations->first()->project->title(), $refund->toAccount->name, $refund->document])->filter()->implode(', ') }}</span>@if ($refund->reversal)<span class="tag loss">Geri alınıb</span>@elsecan('see-order-prices')<b>−{{ azn($refund->amount) }} AZN</b>@endif</div>@endforeach
@include('partials.pages', ['list' => $payments]) @include('partials.pages', ['list' => $refunds])</section>
@endcan
<section id="sifarisler"><h2>Sifarişlər</h2>
@forelse ($orders as $order)<a class="row" href="{{ route('orders.show', $order->id) }}"><strong>Sifariş № {{ $order->number }}</strong><span class="hint">{{ $order->project->title() }}, {{ $order->ordered_at?->format('d.m.Y') }}@can('see-order-prices'), {{ $order->totalText() }}@endcan</span>@include('partials.status', ['status' => $order->status, 'names' => $order::STATUSES])</a>
@empty<p class="empty">Bu təchizatçıya hələ sifariş verilməyib.</p>@endforelse
@include('partials.pages', ['list' => $orders])</section>
<section id="qebullar"><h2>Qəbullar</h2>
@forelse ($receipts as $receipt)<a class="row" href="{{ route('receipts.show', $receipt->id) }}"><strong>{{ $receipt->title() }}</strong><span class="hint">{{ $receipt->project->title() }}, {{ $receipt->received_on->format('d.m.Y') }}</span><b>{{ $receipt->materials }} material</b></a>
@empty<p class="empty">Bu təchizatçıdan hələ material qəbul edilməyib.</p>@endforelse
@include('partials.pages', ['list' => $receipts])</section>
@endsection
