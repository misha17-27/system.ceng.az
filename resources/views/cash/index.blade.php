@extends('layout')
@section('title', 'Kassa və bank')
@section('content')
@php($user = auth()->user())
@php($writes = $user->editsMoney())
@include('partials.tabs')
<div class="head"><h1>Kassa və bank</h1>@if ($accounts->isNotEmpty())<a class="btn quiet" href="{{ route('cash.report') }}">Dövr üzrə hesabat</a>@endif</div>
@if ($accounts->isEmpty())<div class="empty"><p>Hələ hesab yoxdur. @if ($writes)Əvvəlcə kassa və ya bank hesabı açın, sonra ödəniş yazmaq olar.@else Maliyyə əməkdaşı hesab açanda burada görünəcək.@endif</p>@if ($writes)<a class="btn" href="{{ route('cash.account') }}">Hesab aç</a>@endif</div>@else
<div class="cards">@foreach ($accounts as $account)<a class="card" href="{{ route('cash', ['hesab' => $account->id]) }}#emeliyyatlar"><span class="tag">{{ $account::KINDS[$account->kind] }}</span><h2>{{ $account->name }}</h2><dl style="margin-top:12px"><div><dt>Qalıq</dt><dd class="{{ $balances[$account->id]->isNegative() ? 'loss' : '' }}">{{ azn($balances[$account->id]) }} AZN</dd></div></dl></a>@endforeach</div>
@if ($writes)<div class="actions" style="margin-top:20px"><a class="btn" href="{{ route('cash.create', 'daxilolma') }}">Daxilolma yaz</a><a class="btn quiet" href="{{ route('cash.create', 'sifarisciye') }}">Sifarişçiyə qaytarılıb</a><a class="btn quiet" href="{{ route('cash.create', 'qaytarma') }}">Təchizatçı pul qaytarıb</a><a class="btn quiet" href="{{ route('cash.create', 'kocurme') }}">Köçürmə</a><a class="btn quiet" href="{{ route('cash.create', 'duzelis') }}">Qalığı düzəlt</a><a class="btn quiet" href="{{ route('cash.account') }}">Yeni hesab</a></div>@endif
<section id="emeliyyatlar"><div class="head"><h2>Əməliyyatlar{{ $chosen ? ": {$chosen->name}" : '' }}</h2>@if ($chosen)<a href="{{ route('cash') }}#emeliyyatlar">Bütün hesablar</a>@endif</div>
@include('partials.said', ['at' => 'emeliyyatlar'])
@if ($chosen && $writes)<details class="more" style="margin:0 0 18px" @error('name') open @enderror><summary class="btn quiet">Hesabın adını dəyiş</summary>
<form class="narrow left" method="post" action="{{ route('cash.rename', $chosen->id) }}">@csrf @method('put')
@include('partials.input', ['name' => 'name', 'label' => 'Yeni adı', 'value' => $chosen->name, 'hint' => 'Əvvəlki əməliyyatlar da bu adla görünəcək. Bank hesabının nömrəsini yazmayın.', 'extra' => ['maxlength' => 100]])<button class="btn quiet">Yadda saxla</button></form></details>@endif

@if ($operations->isEmpty())<p class="empty">Hələ əməliyyat yoxdur.</p>@else
<table class="grid"><thead><tr><th>Tarix</th><th>Əməliyyat</th><th>Hesab</th><th class="n">Məbləğ, AZN</th>@if ($writes)<th></th>@endif</tr></thead><tbody>
@foreach ($operations as $operation)@php($first = $operation->reverses ?? $operation)@php($open = $first->isWithin($mine))<tr>
<td>{{ $operation->happened_on->format('d.m.Y') }}</td>
<td class="what"><strong>@if ($operation->reverses_id)Geri alındı: @endif {{ $operation->kindFor($user) }}</strong>
@unless ($first->isHiddenFrom($user))<span class="hint">{{ $open ? $first->about($user) : 'Başqa layihə' }}</span>
@if ($operation->reason && $open)<span class="hint">Səbəb: {{ $operation->reason }}</span>@endif @endunless
@includeWhen($open && $operation->kind === 'customer_income', 'partials.files', ['files' => $operation->attachments])
<span class="hint">Yazdı: {{ $operation->user->full_name }}</span></td>
<td>{{ collect([$operation->fromAccount?->name, $operation->toAccount?->name])->filter()->implode(' → ') }}</td>
<td class="n" data-l="Məbləğ, AZN">{{ match (true) { $operation->from_account_id === null || $chosen && $chosen->id === $operation->to_account_id => '+', $operation->to_account_id === null || $chosen => '−', default => '' } }}{{ azn($operation->amount) }}</td>
@if ($writes)<td>@if ($operation->reversal)<span class="tag loss">Geri alınıb</span>@elseif (! $open || $operation->reverses_id)@elseif ($operation->isPayment())<a href="{{ route('payments.show', $operation->id) }}">Ödənişə bax</a>@else @include('partials.danger', ['bag' => "geri{$operation->id}", 'action' => route('cash.reverse', $operation->id), 'text' => 'Geri al', 'question' => 'Səhvdirsə, əks əməliyyat yaradılacaq. Köhnə qeyd qalır.', 'yes' => 'Bəli, geri al'])@endif</td>@endif
</tr>@endforeach</tbody></table>
@include('partials.pages', ['list' => $operations])@endif</section>@endif
@endsection
