@extends('layout')
@section('title', $found->title())
@section('content')
@php($draft = $found->status === 'draft')
@php($open = ! $project->isClosed())
@php($cancels = $open && in_array($found->status, $found::OPEN, true) && $found->canBeCancelledBy(auth()->user()))
<p class="crumb"><a href="{{ route('requests', $project->id) }}">{{ $project->title() }}, material sifarişləri</a></p>
<div class="head"><div><h1>{{ $found->title() }}</h1><p class="hint">{{ $found->user->full_name }}, {{ ($found->sent_at ?? $found->created_at)->format('d.m.Y H:i') }}</p></div>@include('partials.status', ['status' => $found->status, 'names' => $found::STATUSES])</div>
@if ($found->lines->isEmpty())<p class="empty">Sifariş boşdur. Əvvəlcə material əlavə edin.</p>@else
<table class="grid"><thead><tr><th>Kod</th><th>Material</th><th class="n">Miqdar</th><th class="n">Nə vaxta</th><th>Vəziyyət</th>@if ($draft && $open || $cancels || auth()->user()->editsPurchases())<th></th>@endif</tr></thead><tbody>
@foreach ($found->lines as $line)@php($item = $line->item())<tr id="line{{ $line->id }}">
<td class="code">@can('see-stock')<a class="code" href="{{ route('stock.item', [$project->id, $item->ref()]) }}">{{ $item->code() }}</a>@else{{ $item->code() }}@endcan</td>
<td class="what">@include('partials.item')@if ($line->forSite)<span class="hint">{{ $line->forSite->purpose() }}</span>@endif @if ($line->note)<span class="hint">Qeyd: {{ $line->note }}</span>@endif @if ($line->excess_reason)<span class="hint">Artıq sifarişin səbəbi: {{ $line->excess_reason }}</span>@endif @include('partials.files', ['files' => $line->attachments])</td>
<td class="n" data-l="Miqdar">{{ qty($line->quantity) }} {{ $item->unit }}</td>
<td class="n" data-l="Nə vaxta">{{ $line->needed_on->format('d.m.Y') }}</td>
<td class="what">@unless ($draft)@include('partials.status', ['status' => $line->status, 'names' => $line::STATUSES])
@if ($line->stock_quantity !== null)<span class="hint">Anbardan: {{ qty($line->stock_quantity) }} {{ $item->unit }}</span><span class="hint">Təchizatçıya sifariş: {{ qty($ordered[$line->id] ?? 0) }}, gəlib: {{ qty($arrived[$line->id] ?? 0) }} {{ $item->unit }}</span>@endif @isset($elsewhere[$line->id])<span class="hint">O cümlədən başqa binada dərhal istifadə olunub: {{ qty($elsewhere[$line->id]) }} {{ $item->unit }}</span>@endisset @isset($here[$line->id])<span class="hint">Anbarda bu sifariş üçün ayrılıb: {{ qty($here[$line->id]) }} {{ $item->unit }}</span>@endisset @isset($handed[$line->id])<span class="hint">Sahəyə verilib: {{ qty($handed[$line->id]) }} {{ $item->unit }}</span>@endisset @if ($line->isDecided() && isset($freed[$line->id]))<span class="hint">Sərbəst buraxılıb: {{ qty($freed[$line->id]->quantity) }} {{ $item->unit }}. Səbəb: {{ $freed[$line->id]->reason }}</span>@endif

@if ($line->cancel_reason)<span class="hint">Səbəb: {{ $line->cancel_reason }}</span>@endif @if (in_array($line->status, ['waiting', 'progress', 'partial'], true))@include('approvals.state')@endif @endunless</td>
@if ($draft && $open)<td><form method="post" action="{{ route('requests.remove', [$found->id, $line->id]) }}">@csrf @method('delete')<button class="btn quiet">Sil</button></form></td>
@elseif ($cancels || auth()->user()->editsPurchases())<td>
@if ($open && auth()->user()->editsPurchases() && $line->stock_quantity !== null && $line->status !== 'cancelled' && ! ($reserved[$line->id] ?? null)?->isPositive() && ! isset($handed[$line->id]))<form method="post" action="{{ route('purchases.decide', $line->id) }}">@csrf<input type="hidden" name="undo" value="1"><button class="btn quiet">Qərarı geri götür</button></form>@error('stock', "line{$line->id}")<p class="wrong" role="alert">{{ $message }}</p>@enderror @endif
@if ($cancels && $found->lines->count() > 1 && ! in_array($line->status, ['cancelled', 'done'], true))@include('partials.danger', ['bag' => "cancel{$line->id}", 'action' => route('requests.cancel', [$found->id, $line->id]), 'text' => 'Sətri ləğv et', 'question' => 'Bu material artıq lazım deyil?', 'yes' => 'Bəli, ləğv et'])@endif</td>@endif
</tr>@endforeach</tbody></table>@endif
@php($asked = $draft && $open ? $found->lines->filter(fn ($line) => $errors->has("reasons.{$line->id}") || old("reasons.{$line->id}")) : collect())
@if ($asked->isNotEmpty())<section><h2>Səbəbini yazın</h2><p>Siz bu sifarişi yazandan sonra ehtiyac dəyişib.</p>
<form class="narrow left" method="post" action="{{ route('requests.send', $found->id) }}">@csrf
@foreach ($asked as $line)@include('partials.cell', ['key' => "reasons.{$line->id}", 'label' => "{$line->item()->code()} {$line->item()->name}", 'value' => '', 'number' => false])@endforeach
<button class="btn">Sifarişi göndər</button></form></section>@endif
<div class="actions" style="margin-top:20px">
@if ($draft && $open)
@if ($found->lines->isNotEmpty() && $asked->isEmpty())<form method="post" action="{{ route('requests.send', $found->id) }}">@csrf<button class="btn">Sifarişi göndər</button></form>@endif
<a class="btn {{ $found->lines->isEmpty() ? '' : 'quiet' }}" href="{{ route('requests.line', $found->id) }}">Material əlavə et</a>
@include('partials.danger', ['bag' => 'drop', 'action' => route('requests.drop', [$project->id, $found->id]), 'text' => 'Qaralamanı sil', 'question' => 'Yazdıqlarınız və əlavə etdiyiniz fayllar silinəcək.', 'yes' => 'Bəli, sil', 'deletes' => true])
@elseif ($open && auth()->user()->editsPurchases() && $found->lines->contains('status', 'waiting'))<a class="btn" href="{{ route('purchases') }}">Satınalmaya keç</a>@endif
@if ($cancels)@include('partials.danger', ['bag' => 'cancel', 'action' => route('requests.cancel', $found->id), 'text' => 'Sifarişi ləğv et', 'question' => 'Hələ alınmamış bütün materiallar ləğv ediləcək.', 'yes' => 'Bəli, sifarişi ləğv et'])@endif
</div>
@endsection
