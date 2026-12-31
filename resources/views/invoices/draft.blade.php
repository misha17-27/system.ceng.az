@extends('layout')
@section('title', $invoice->title())
@section('content')
@php($bare = $invoice->lines->isEmpty())
@php($gap = $counted->minus($invoice->total))
@php($mounted = $invoice->lines->contains('is_labour', true))
<p class="crumb"><a href="{{ route('invoices') }}">İnvoyslar</a></p>
<div class="head"><div><h1>{{ $invoice->title() }}</h1><p class="hint">{{ $invoice->supplier->name }}, {{ $invoice->dated_on->format('d.m.Y') }}@if ($invoice->due_on), son ödəniş: {{ $invoice->due_on->format('d.m.Y') }}@endif</p></div><span class="tag preparing">Qaralama</span></div>
@include('partials.files', ['files' => $invoice->attachments])
<p><a href="{{ route('invoices.edit', $invoice->id) }}">Nömrəni, tarixi və ya məbləği düzəlt</a></p>
@if ($same)<p class="note warning">Bu təchizatçının eyni nömrəli invoysu artıq var: @if ($sameOpens)<a href="{{ route('invoices.show', $same->id) }}">{{ $same->title() }}, {{ $same->dated_on->format('d.m.Y') }}</a>@else{{ $same->title() }}, {{ $same->dated_on->format('d.m.Y') }}@endif. Eyni invoysu iki dəfə yazmayın.</p>@endif
@foreach (['lines', 'same'] as $key)@error($key)<p class="note error" role="alert">{{ $message }}</p>@enderror @endforeach
@if ($errors->has('lines.*'))<p class="note error" role="alert">Qırmızı xanaları düzəldin.</p>@endif
<form method="post" action="{{ route('invoices.save', $invoice->id) }}">@csrf
<button class="first" name="action" value="keep" tabindex="-1" aria-hidden="true">Hesabla</button>
@if ($bare)<p class="empty">Hələ material yoxdur. İnvoysda yazılan materialları əlavə edin. Montaj ayrıca sətirlə yazılıbsa, onu da əlavə edin.</p>
@else<table class="grid"><thead><tr><th>Kod</th><th>{{ $mounted ? 'Material və montaj' : 'Material' }}</th><th>Miqdar</th><th>Qiymət, AZN</th><th class="n">Məbləğ, AZN</th><th></th></tr></thead><tbody>
@foreach ($invoice->lines as $line)@php($item = $line->item())<tr>
<td class="code">{{ $item->code() }}</td><td class="what">@include('partials.item')<span class="hint">{{ $line->project->title() }}</span>@if ($line->is_labour)<span class="tag plain">Montaj</span>@else @include('invoices.compare', ['priced' => true]) @include('invoices.labour', ['priced' => true])<button class="link" name="action" value="split-{{ $line->id }}">{{ $line->hasLabour() ? 'Montajı dəyiş' : 'Qiymətə montaj da daxildir' }}</button>@endif</td>
<td class="n edit">@include('partials.cell', ['key' => "lines.{$line->id}.quantity", 'label' => "Miqdar, {$item->unit}", 'value' => Brick\Math\BigDecimal::of($line->quantity)->isZero() ? '' : str_replace("\u{00A0}", '', qty($line->quantity))])</td>
<td class="n edit">@include('partials.cell', ['key' => "lines.{$line->id}.price", 'label' => "1 {$item->unit} üçün qiymət, AZN", 'value' => str_replace("\u{00A0}", '', qty($line->price))])</td>
<td class="n" data-l="Məbləğ, AZN">@if ($line->total() === null)<span class="unknown">qiymət yazılmayıb</span>@else{{ azn($line->total()) }}@endif</td>
<td><button class="btn quiet" name="action" value="remove-{{ $line->id }}">Sil</button></td></tr>@endforeach</tbody></table>
<dl class="sums small"><div><dt>{{ $mounted ? 'Material və montajın cəmi' : 'Materialların cəmi' }}</dt><dd>{{ azn($sum) }} AZN</dd></div>
@foreach (['Endirim' => $invoice->discount, 'Çatdırılma' => $invoice->delivery] as $name => $part)@if (Brick\Math\BigDecimal::of($part ?? 0)->isPositive())<div><dt>{{ $name }}</dt><dd>{{ $name === 'Endirim' ? '−' : '+' }}{{ azn($part) }} AZN</dd></div>@endif @endforeach
<div><dt>Hesablanan yekun</dt><dd>{{ azn($counted) }} AZN</dd></div><div><dt>İnvoysda yazılan yekun</dt><dd>{{ azn($invoice->total) }} AZN</dd></div></dl>
@if ($gap->isZero())<p class="note success">Hesablanan yekun invoysla düz gəlir.</p>@else<p class="note warning">Fərq: {{ azn($gap->abs()) }} AZN, hesablanan yekun {{ $gap->isPositive() ? 'çoxdur' : 'azdır' }}. Miqdarı və qiyməti yoxlayın, sonra “Hesabla” düyməsini basın.</p>@endif
@if ($same)<label class="check"><input type="checkbox" name="confirm_same" value="1"> <span>Bəli, bu başqa invoysdur, nömrə düzdür</span></label>@endif @endif
<div class="actions" style="margin-top:20px">@unless ($bare)<button class="btn" name="action" value="post">İnvoysu təsdiqlə</button>@endunless
<button class="btn {{ $bare && $unbilled->isEmpty() ? '' : 'quiet' }}" name="action" value="add">Material əlavə et</button><button class="btn quiet" name="action" value="montage">Montaj əlavə et</button>@unless ($bare)<button class="btn quiet" name="action" value="keep">Hesabla</button>@endunless</div>
@if ($unbilled->isNotEmpty())<section><h2>Gəlib, amma invoysu yoxdur</h2><p class="hint">Bu təchizatçının qəbul edilmiş, hələ heç bir invoysda olmayan materialları.</p>
@foreach ($unbilled as $lines)@php($receipt = $lines->first()->receipt)@if ($loop->index === 10)<details class="more"><summary class="btn quiet">Əvvəlki qəbullar: {{ $unbilled->count() - 10 }}</summary>@endif<div class="row"><strong>{{ $receipt->title() }}, {{ $receipt->received_on->format('d.m.Y') }}</strong><span class="hint">{{ $receipt->project->title() }}: {{ $lines->map(fn ($line) => $line->item()->name.', '.qty($line->left).' '.$line->item()->unit)->implode('; ') }}</span><button class="btn {{ $bare && $loop->first ? '' : 'quiet' }}" name="action" value="receipt-{{ $receipt->id }}">Əlavə et</button></div>@endforeach @if ($unbilled->count() > 10)</details>@endif</section>@endif
</form>
<hr>@include('partials.danger', ['bag' => 'drop', 'action' => route('invoices.drop', $invoice->id), 'text' => 'Qaralamanı sil', 'question' => 'Yazdıqlarınız və əlavə etdiyiniz fayllar silinəcək.', 'yes' => 'Bəli, sil', 'deletes' => true])
@endsection
