@extends('layout')
@section('title', $invoice->title())
@section('content')
@php($user = auth()->user())
@php($priced = $user->seesOrderPrices())
@php($posted = $invoice->status === 'posted')
<p class="crumb"><a href="{{ route('invoices') }}">İnvoyslar</a></p>
<div class="head"><div><h1>{{ $invoice->title() }}</h1><p class="hint"><a href="{{ route('suppliers.show', $invoice->supplier_id) }}">{{ $invoice->supplier->name }}</a>, {{ $invoice->dated_on->format('d.m.Y') }}@if ($invoice->due_on), son ödəniş: {{ $invoice->due_on->format('d.m.Y') }}@endif. Yazdı: {{ $invoice->user->full_name }}</p></div>@include('partials.status', ['status' => $state, 'names' => $invoice::STATUSES])</div>
@if ($invoice->cancel_reason)<p class="note warning">Ləğv edilib. Səbəb: {{ $invoice->cancel_reason }}</p>@endif
@unless ($whole)<p class="note">Bu invoysda başqa layihələrin də materialı var. Burada yalnız sizin layihələriniz göstərilir.</p>@endunless
@if ($priced && $posted)<dl class="sums"><div><dt>Məbləğ</dt><dd>{{ azn($amount) }} AZN</dd></div>
@if ($returned->isPositive())<div><dt>Qaytarılan material</dt><dd>−{{ azn($returned) }} AZN</dd></div>@endif
<div><dt>Ödənilib</dt><dd>{{ azn($amount->minus($returned)->minus($left)) }} AZN</dd></div><div><dt>Qalıb</dt><dd>{{ azn($left) }} AZN</dd></div></dl>@endif
@if ($user->editsMoney() && $posted)<div class="actions" style="margin-bottom:20px">@if ($left->isPositive())<a class="btn" href="{{ route('payments.create', ['invoys' => $invoice->id]) }}">Ödəniş yaz</a>@endif
@if ($cancels)@include('partials.danger', ['bag' => 'cancel', 'action' => route('invoices.cancel', $invoice->id), 'text' => 'İnvoysu ləğv et', 'question' => 'Bu invoysun borcu silinəcək. Ödənilən pul təchizatçıya olan başqa borcu azaldacaq, borc yoxdursa, avans kimi qalacaq.'.($linked->isEmpty() ? '' : ' Montajı bu invoysda olan ustaların işi yenidən maya dəyərinə və borca yazılacaq:'), 'points' => $linked->map->said()->all(), 'yes' => 'Bəli, invoysu ləğv et'])@endif</div>@endif
<table class="grid"><thead><tr><th>Kod</th><th>{{ $lines->contains('is_labour', true) ? 'Material və montaj' : 'Material' }}</th><th class="n">Miqdar</th>@if ($priced)<th class="n">Qiymət, AZN</th><th class="n">Məbləğ, AZN</th>@endif</tr></thead><tbody>
@foreach ($lines as $line)@php($item = $line->item())<tr>
<td class="code">{{ $item->code() }}</td><td class="what">@include('partials.item')<span class="hint">{{ $line->project->title() }}</span>@if ($line->is_labour)<span class="tag plain">Montaj</span>@else @if ($posted)@include('invoices.compare')@endif @include('invoices.labour')@if ($posted && $user->editsMoney() && ! $line->project->isClosed() && $line->total()->isPositive())<a href="{{ route('invoices.split', [$invoice->id, $line->id]) }}">{{ $line->hasLabour() && $line->labour->amount !== null ? 'Montajı dəyiş' : 'Paketi böl' }}</a>@endif @endif</td>
<td class="n" data-l="Miqdar">{{ qty($line->quantity) }} {{ $item->unit }}</td>
@if ($priced)<td class="n" data-l="Qiymət, AZN">{{ price($line->price) }}</td><td class="n" data-l="Məbləğ, AZN">{{ azn($line->total()) }}</td>@endif</tr>@endforeach</tbody></table>
@if ($priced)@php($shares = collect(['Endirim' => $lines->pluck('discount'), 'Çatdırılma' => $lines->pluck('delivery')])->map(fn ($parts) => App\Support\Money\Debts::sum($parts))->filter->isPositive())
@if ($shares->isNotEmpty())<p class="hint" style="margin-top:12px">{{ $shares->map(fn ($part, $name) => "{$name}: ".azn($part).' AZN')->implode(', ') }}. Bu məbləğ sətirlər arasında dəyərinə görə bölünüb.</p>@endif
@if ($parts->count() > 1)<section><h2>Layihələr üzrə</h2>@foreach ($parts as $part)<div class="row"><strong>{{ $lines->firstWhere('project_id', $part['project'])->project->title() }}</strong><span class="hint">Qalıb: {{ azn($part['left']) }} AZN</span><b>{{ azn($part['amount']) }} AZN</b></div>@endforeach</section>@endif @endif
<section><h2>Ödənişlər</h2>
@forelse ($payments as $payment)<a class="row" href="{{ route('payments.show', $payment->operation_id) }}"><strong>{{ $payment->operation->title() }}</strong><span class="hint">{{ $payment->operation->happened_on->format('d.m.Y') }}, {{ $payment->project->title() }}@if ($priced), {{ azn($payment->amount) }} AZN @endif</span>@if ($payment->operation->reversal)<span class="tag loss">Geri alınıb</span>@endif</a>
@empty<p class="empty">{{ $state === 'paid' ? 'Bu invoys avansla və ya qaytarılan materialla bağlanıb.' : 'Hələ ödəniş yoxdur.' }}</p>@endforelse</section>
<section><h2>Fayl</h2>@if ($priced && $whole)@include('partials.files', ['files' => $invoice->attachments])@else<p class="hint">Fayl var. Orada {{ $whole ? 'qiymətlər' : 'başqa layihələrin məlumatı' }} göründüyü üçün o, hamıya açıq deyil.</p>@endif

@if ($user->editsMoney() && $posted && $whole)<form class="narrow left" style="margin-top:14px" method="post" action="{{ route('invoices.attach', $invoice->id) }}" enctype="multipart/form-data">@csrf
@include('partials.input', ['name' => 'file', 'label' => 'Daha bir fayl', 'type' => 'file', 'hint' => 'İnvoysun başqa səhifəsi və ya düzgün surəti. JPG, PNG və ya PDF, ən çox 10 MB.', 'extra' => ['accept' => 'image/jpeg,image/png,application/pdf']])
<button class="btn quiet">Faylı əlavə et</button></form>@endif</section>
@endsection
