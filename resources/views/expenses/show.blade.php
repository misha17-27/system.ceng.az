@extends('layout')
@section('title', $expense->title())
@section('content')
@php($user = auth()->user())
@php($priced = $user->seesOrderPrices())
<p class="crumb"><a href="{{ route('expenses') }}">Əlavə xərclər</a></p>
<div class="head"><div><h1>{{ $expense->category->name }}, {{ $expense->payee }}</h1><p class="hint">{{ $expense->title() }}, {{ $expense->project->title() }}, {{ $expense->spent_on->format('d.m.Y') }}. Yazdı: {{ $expense->user->full_name }}</p></div>@include('partials.status', ['status' => $state, 'names' => $expense::STATUSES])</div>
@if ($expense->cancelled_at)<p class="note warning">Ləğv edilib. Səbəb: {{ $expense->cancel_reason }}</p>@endif
@if ($expense->estimateLine)<p>Smetanın sətri: <span class="code">{{ $expense->estimateLine->code() }}</span> {{ $expense->estimateLine->name }}</p>@endif
@if ($priced)<dl class="sums"><div><dt>Məbləğ</dt><dd>{{ azn($expense->amount) }} AZN</dd></div>@unless ($expense->cancelled_at)<div><dt>Ödənilib</dt><dd>{{ azn($paid) }} AZN</dd></div><div><dt>Borc</dt><dd>{{ azn($left) }} AZN</dd></div>@endunless</dl>@endif
@if ($user->editsMoney() && ! $expense->cancelled_at)<div class="actions">@if ($left->isPositive())<a class="btn" href="{{ route('expenses.pay', $expense->id) }}">Ödəniş yaz</a>@endif
@if ($paid->isPositive())<p class="hint">Xərc səhvdirsə, əvvəlcə ödənişi geri alın, sonra xərci ləğv edin.</p>@elseif (! $expense->project->isClosed())@include('partials.danger', ['bag' => 'cancel', 'action' => route('expenses.cancel', $expense->id), 'text' => 'Xərci ləğv et', 'question' => 'Xərc və onun borcu layihədən çıxarılacaq. Qeyd tarixçədə qalır.', 'yes' => 'Bəli, ləğv et'])@endif</div>@endif
<section><h2>Ödənişlər</h2>
@forelse ($expense->allocations as $part)<a class="row" href="{{ route('payments.show', $part->operation_id) }}"><strong>{{ $part->operation->title() }}</strong><span class="hint">{{ $part->operation->happened_on->format('d.m.Y') }}, {{ $part->operation->fromAccount->name }}</span>@if ($part->operation->reversal)<span class="tag loss">Geri alınıb</span>@elseif ($priced)<b>{{ azn($part->amount) }} AZN</b>@endif</a>
@empty<p class="empty">Hələ ödəniş yoxdur.</p>@endforelse</section>
@php($adds = $user->editsMoney() && ! $expense->cancelled_at)
@if ($adds || $expense->attachments->isNotEmpty())<section><h2>Fayl</h2>@if ($priced)@include('partials.files', ['files' => $expense->attachments])@else<p class="hint">Fayl var. Orada məbləğ göründüyü üçün o, hamıya açıq deyil.</p>@endif

@if ($adds)<form class="narrow left" style="margin-top:14px" method="post" action="{{ route('expenses.attach', $expense->id) }}" enctype="multipart/form-data">@csrf
@include('partials.input', ['name' => 'file', 'label' => 'Fayl seçin', 'type' => 'file', 'hint' => 'Qəbz, akt və ya hesab. JPG, PNG və ya PDF, ən çox 10 MB.', 'extra' => ['accept' => 'image/jpeg,image/png,application/pdf']])
<button class="btn quiet">Faylı əlavə et</button></form>@endif</section>@endif
@endsection
