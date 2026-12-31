@extends('layout')
@section('title', 'Satınalma')
@section('content')
@include('partials.tabs')
<h1>Satınalma</h1>
@can('edit-purchases')
<section style="margin-top:16px"><h2>Qərar gözləyən materiallar</h2>
@if ($undecided > $waiting->count())<p class="hint">Cəmi {{ $undecided }} material qərar gözləyir, burada ilk {{ $waiting->count() }} material var. Qərar verdikcə qalanları da görünəcək.</p>@endif
@forelse ($waiting as $line)@php($item = $line->item())@php($bag = $errors->getBag("line{$line->id}"))
<div class="task" id="line{{ $line->id }}"><div><h3><span class="code">{{ $item->code() }}</span> {{ $item->name }}</h3>
<p><strong>{{ qty($line->quantity) }} {{ $item->unit }}</strong>, {{ $line->needed_on->format('d.m.Y') }} tarixinə{{ $line->forSite ? ", {$line->forSite->purpose()}" : '' }} @if ($line->needed_on->isPast() && ! $line->needed_on->isToday())<span class="tag loss plain">gecikir</span>@endif</p>
@include('purchases.need')
<p class="hint">{{ $line->request->project->title() }}, <a href="{{ route('requests.show', $line->request_id) }}">sifariş № {{ $line->request->number }}</a>, {{ $line->request->user->full_name }}</p>
@if ($line->extraMaterial)@include('items.extra', ['extra' => $line->extraMaterial])@endif
@if ($line->note)<p class="hint">Qeyd: {{ $line->note }}</p>@endif @if ($line->excess_reason)<p class="hint">Artıq sifarişin səbəbi: {{ $line->excess_reason }}</p>@endif
@unless ($item->isApproved())<span class="tag preparing plain">yoxlama gözləyir</span>@endunless @include('partials.files', ['files' => $line->attachments])</div>
<form method="post" action="{{ route('purchases.decide', $line->id) }}">@csrf
@php($told = $line->part->told($line->request->project, isShared: $line->request->project->shares($item))){{-- A refusal has the same numbers. --}}@php($isTold = str_contains($bag->first('stock'), $told))
@if ($line->here->isPositive())
<div class="field @if ($bag->has('stock')) bad @endif"><label for="s{{ $line->id }}">Anbardan götür, {{ $item->unit }}</label>
<input id="s{{ $line->id }}" name="stock" inputmode="decimal" autocomplete="off" value="{{ $bag->has('stock') ? old('stock') : str_replace("\u{00A0}", '', qty(Brick\Math\BigDecimal::min($line->here, $line->quantity))) }}">
@unless ($isTold)<div class="hint">Anbarda {{ qty($line->part->stock->at('stock')) }} {{ $item->unit }} var.@if ($line->part->total()->isPositive()) Bu sifariş üçün anbardan ən çox {{ qty($line->here) }} {{ $item->unit }} götürmək olar. {{ $told }}@endif Qalanı satın alınacaq.</div>@endunless
@if ($bag->has('stock'))<p class="wrong" role="alert">{{ $bag->first('stock') }}</p>@endif</div>
<button class="btn wide">Qərarı saxla</button>
@else
@if ($line->alike)@php($lies = collect($line->alike)->map(fn ($quantity, $code) => "{$code}, ".qty($quantity)." {$item->unit}")->implode('; '))
@if ($line->isThere)<p class="note warning">Anbarda bu kodla yoxdur, amma eyni material başqa kodla var: {{ $lies }}. Yenisini almayın: sifarişi göndərən əməkdaş materialı həmin kodla yazsın.</p>
@else<p class="hint">Anbarda bu kodla yoxdur. Eyni material başqa kodla var, amma bu sifarişə çatmır: {{ $lies }}.</p>@endif
@else<p class="hint">{{ $line->part->stock->at('stock')->isPositive() ? 'Anbarda sərbəst material yoxdur. '.($isTold ? '' : $told) : 'Anbarda yoxdur.' }}</p>@endif<input type="hidden" name="stock" value="0">
@if ($bag->has('stock'))<p class="wrong" role="alert">{{ $bag->first('stock') }}</p>@endif
<button class="btn {{ $line->isThere ? 'quiet ' : '' }}wide">Satın al</button>
@endif</form></div>
@empty<p class="empty">Qərar gözləyən material yoxdur. Sahədən yeni sifariş gələndə burada görünəcək.</p>@endforelse</section>
@if ($toBuy->isNotEmpty())<section><h2>Satın alınmalıdır</h2>
@foreach ($toBuy as $projectId => $lines)<div class="head" style="margin-top:18px"><strong>{{ $lines->first()->request->project->title() }}</strong><a class="btn" href="{{ route('orders.create', $projectId) }}">Təchizatçıya sifariş yarat</a></div>
@foreach ($lines as $line)<a class="row" href="{{ route('requests.show', $line->request_id) }}"><strong><span class="code">{{ $line->item()->code() }}</span> {{ $line->item()->name }}</strong><span class="hint">{{ $line->needed_on->format('d.m.Y') }} tarixinə, sifariş № {{ $line->request->number }}@if ($line->need)<br>{{ $line->need->work->task->titleBeside($line->item()->site_id) }}, son alış günü: <span class="{{ $line->need->state() === 'missed' ? 'loss' : '' }}">{{ $line->need->buyBy()->format('d.m.Y') }}</span>@if ($line->need->lacksTerm()) (çatdırılma müddəti yazılmayıb)@endif @endif @includeWhen($clearance->state($line->item()) !== 'free', 'approvals.state', ['item' => $line->item(), 'linked' => false])</span><b>{{ qty($line->left) }} {{ $line->item()->unit }}</b></a>@endforeach
@endforeach</section>@endif
@endcan
<section id="sifarisler"><h2>Təchizatçıya sifarişlər</h2>
@forelse ($orders as $order)<a class="row" href="{{ route('orders.show', $order->id) }}"><strong>Sifariş № {{ $order->number }}, {{ $order->supplier->name }}</strong><span class="hint">{{ implode(', ', array_filter([
  $order->project->title(),
  auth()->user()->can('see-order-prices') ? $order->totalText() : null,
  $order->isOpen() && $order->expected_on ? 'gözlənilir: '.$order->expected_on->format('d.m.Y') : null,
])) }}@if ($order->isOpen() && $order->expected_on?->isBefore(today()))<span class="loss">, gecikir</span>@endif</span>@include('partials.status', ['status' => $order->status, 'names' => $order::STATUSES])</a>
@empty<p class="empty">Hələ təchizatçıya sifariş verilməyib.</p>@endforelse
@include('partials.pages', ['list' => $orders])</section>
@endsection
