@extends('layout')
@section('title', $payment->title())
@section('content')
@php($user = auth()->user())
@php($priced = $user->seesOrderPrices())
@php($parts = $payment->allocations->whereIn('project_id', $mine))
@php($whole = $payment->isWithin($mine))
<p class="crumb"><a href="{{ route('payments') }}">Ödənişlər</a></p>
<div class="head"><div><h1>{{ $payment->title() }}</h1><p class="hint">@if ($payment->supplier)<a href="{{ route('suppliers.show', $payment->supplier_id) }}">{{ $payment->supplier->name }}</a>, @elseif ($payment->performer)<a href="{{ route('performers.show', $payment->performer_id) }}">{{ $payment->performer->name }}</a>, @endif{{ $payment->happened_on->format('d.m.Y') }}. Yazdı: {{ $payment->user->full_name }}</p></div><span class="tag {{ $payment->reversal ? 'loss' : 'active' }}">{{ $payment->reversal ? 'Geri alınıb' : 'Ödənilib' }}</span></div>
@if ($payment->reversal)<p class="note warning">{{ $payment->reversal->happened_on->format('d.m.Y') }} tarixində geri alınıb: {{ $payment->reversal->user->full_name }}. Səbəb: {{ $payment->reversal->reason }}</p>@endif
@unless ($whole)<p class="note">Bu ödənişdə başqa layihələrin də payı var. Burada yalnız sizin layihələriniz göstərilir.</p>@endunless
<dl class="sums">@if ($priced)<div><dt>Məbləğ</dt><dd>{{ azn(App\Support\Money\Debts::sum($parts->pluck('amount'))) }} AZN</dd></div>@endif
<div><dt>Hesab</dt><dd>{{ $payment->fromAccount->name }}</dd></div>@if ($payment->document)<div><dt>Sənəd</dt><dd>{{ $payment->document }}</dd></div>@endif</dl>
<section><h2>Nə üçün ödənilib</h2>
@foreach ($parts as $part)
@if ($part->invoice)<a class="row" href="{{ route('invoices.show', $part->invoice_id) }}"><strong>{{ $part->invoice->title() }}</strong>@elseif ($part->expense)<a class="row" href="{{ route('expenses.show', $part->expense_id) }}"><strong>{{ $part->expense->title() }}, {{ $part->expense->category->name }}, {{ $part->expense->payee }}</strong>@else<a class="row" href="{{ route('projects.show', $part->project_id) }}"><strong>{{ $payment->purposeName() ?? 'Avans' }}</strong>@endif
<span class="hint">{{ $part->project->title() }}</span>@if ($priced)<b>{{ azn($part->amount) }} AZN</b>@endif</a>
@endforeach</section>
@php($files = $list->flatMap->attachments)
@if ($files->isNotEmpty())<section><h2>Fayl</h2>@include('partials.files')</section>@endif
@if ($list->count() > 1)<section id="siyahi"><h2>Eyni siyahı ilə ödənilib</h2>
@foreach ($list as $other)@continue($other->is($payment))<a class="row" href="{{ route('payments.show', $other->id) }}"><strong>{{ $other->performer->name }}</strong><span class="hint">{{ $other->title() }}, {{ $other->purposeName() }}</span>@if ($other->reversal)<span class="tag loss">Geri alınıb</span>@elseif ($priced)<b>{{ azn($other->amount) }} AZN</b>@endif</a>
@endforeach</section>@endif
@if ($user->editsMoney() && $whole && ! $payment->reversal)<section>@include('partials.danger', ['bag' => "geri{$payment->id}", 'action' => route('cash.reverse', $payment->id), 'text' => 'Ödənişi geri al', 'question' => 'Səhv yazılıbsa, pul hesaba qayıdacaq və '.($payment->performer ? 'ustaya borc yenidən hesablanacaq.' : 'borc yenidən yaranacaq.').' Köhnə qeyd tarixçədə qalır.', 'yes' => 'Bəli, geri al'])</section>@endif
@endsection
