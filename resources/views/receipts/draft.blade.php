@extends('layout')
@section('title', $receipt->title())
@section('content')
@php($priced = $receipt->source === 'company' && auth()->user()->seesCosts())
@php($ordered = $receipt->lines->contains(fn ($line) => $line->orderLine !== null))
@php($direct = $receipt->lines->contains(fn ($line) => $line->item()->isApproved() || $line->used_up))
<p class="crumb"><a href="{{ route('stock', $project->id) }}">{{ $project->title() }}, anbar</a></p>
<div class="head"><div><h1>{{ $receipt->title() }}</h1><p class="hint">{{ $receipt->sourceText() }}, {{ $receipt->received_on->format('d.m.Y') }}@if ($receipt->order), sifariş № {{ $receipt->order->number }}@endif</p></div><span class="tag preparing">Qaralama</span></div>
@include('partials.files', ['files' => $receipt->attachments])
@if ($receipt->lines->isEmpty())<p class="empty">Hələ material yoxdur. Gələn materialı əlavə edin.</p>
<p><a class="btn" href="{{ route('receipts.line', $receipt->id) }}">Material əlavə et</a></p>
@else
<p>Gələn miqdarı yoxlayın. Bir material gəlməyibsə, xanasını boş saxlayın.</p>
@foreach (['lines', 'over', 'unagreed'] as $key)@error($key)<p class="note error" role="alert">{{ $message }}</p>@enderror @endforeach
@if ($errors->has('lines.*') && ! $errors->has('over'))<p class="note error" role="alert">Qırmızı xanaları düzəldin.</p>@endif
<form method="post" action="{{ route('receipts.save', $receipt->id) }}">@csrf
<button class="first" name="action" value="keep" tabindex="-1" aria-hidden="true">Saxla</button>
<table class="grid"><thead><tr><th>Kod</th><th>Material</th>@if ($ordered)<th class="n">Sifarişdə qalıb</th>@endif<th>Gəlib</th>@if ($priced)<th>Qiymət, AZN</th>@endif @if ($direct)<th>Dərhal istifadə</th>@endif<th></th></tr></thead><tbody>
@foreach ($receipt->lines as $line)@php($item = $line->item())<tr>
<td class="code">{{ $item->code() }}</td><td class="what">@include('partials.item')@if ($line->orderLine && $line->orderLine->order_id !== $receipt->order_id)<span class="hint">{{ $line->orderLine->order->title() }}</span>@endif @if ($approval = $agreed->get($line->id))@include('receipts.fits')@elseif ($clearance->lacksFor($line))<span class="wrong">Sifarişçi bu materialı təsdiqləməyib. Qəbul etmək olar, amma layihə rəhbərinə xəbər gedəcək.</span>@endif</td>
@if ($ordered)<td class="n" data-l="Sifarişdə qalıb">@if ($line->orderLine){{ qty(Brick\Math\BigDecimal::max(Brick\Math\BigDecimal::of($line->orderLine->quantity)->minus($received[$line->order_line_id] ?? 0), 0)) }} {{ $item->unit }}@else sifarişdə yoxdur @endif</td>@endif
<td class="n edit">@include('partials.cell', ['key' => "lines.{$line->id}.quantity", 'label' => "Gəlib, {$item->unit}", 'value' => Brick\Math\BigDecimal::of($line->quantity)->isZero() ? '' : str_replace("\u{00A0}", '', qty($line->quantity))])</td>
@if ($priced)@if ($line->order_line_id)<td class="n" data-l="Qiymət, AZN">@if ($line->price === null)<span class="unknown">məlum deyil</span>@else{{ price($line->price) }}@endif</td>@else<td class="n edit">@include('partials.cell', ['key' => "lines.{$line->id}.price", 'label' => "1 {$item->unit} üçün qiymət, AZN", 'value' => str_replace("\u{00A0}", '', qty($line->price))])</td>@endif @endif
@if ($direct)<td data-l="Dərhal istifadə">@include('receipts.direct')</td>@endif
<td>@unless ($line->orderLine && $line->orderLine->order_id === $receipt->order_id)<button class="btn quiet" name="action" value="remove-{{ $line->id }}">Sil</button>@endunless</td>
</tr>@endforeach</tbody></table>
@if ($errors->has('over') || old('confirm_over'))<label class="check"><input type="checkbox" name="confirm_over" value="1" @checked(old('confirm_over'))> <span>Bəli, miqdar düzdür, bu qədər gəlib</span></label>@endif
@if ($errors->has('unagreed') || old('confirm_unagreed'))<label class="check"><input type="checkbox" name="confirm_unagreed" value="1" @checked(old('confirm_unagreed'))> <span>Bəli, bu material gəlib, sifarişçi onu təsdiqləməyib</span></label>@endif
<div class="actions" style="margin-top:20px"><button class="btn" name="action" value="post">Qəbulu təsdiqlə</button><button class="btn quiet" name="action" value="add">Material əlavə et</button></div></form>@endif
<hr>@include('partials.danger', ['bag' => 'drop', 'action' => route('receipts.drop', [$project->id, $receipt->id]), 'text' => 'Qaralamanı sil', 'question' => 'Yazdıqlarınız və əlavə etdiyiniz fayllar silinəcək.', 'yes' => 'Bəli, sil', 'deletes' => true])
@endsection
