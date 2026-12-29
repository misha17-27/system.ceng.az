@extends('layout')
@section('title', $offer->title())
@section('content')
@php($user = auth()->user())
@php($costs = $user->seesCosts())
<p class="crumb"><a href="{{ route('tenders.show', $project->id) }}">{{ $project->title() }}</a></p>
<div class="head"><div><h1>{{ $offer->title() }}</h1><p class="hint">{{ collect($heading)->filter()->implode(', ') }}<br>{{ $estimates->implode('; ') }}<br>Hazırladı: {{ $offer->user->full_name }}, {{ $offer->created_at->format('d.m.Y') }}@if ($offer->approved_at)<br>Təsdiqlədi: {{ $offer->approver->full_name }}, {{ $offer->approved_at->format('d.m.Y H:i') }}@endif @if ($offer->submitted_on)<br>Sifarişçiyə təqdim edilib: {{ $offer->submitted_on->format('d.m.Y') }}@endif</p></div>@include('partials.status', ['status' => $offer->state(), 'names' => $offer::STATUSES])</div>
@if ($offer->return_reason)<p class="note {{ $offer->status === 'returned' ? 'warning' : '' }}">{{ $offer->status === 'returned' ? 'Geri qaytarılıb' : 'Əvvəl geri qaytarılmışdı' }}: {{ $offer->return_reason }}</p>@endif
@if ($outdated)<p class="note warning">Bu versiya təsdiqlənəndən sonra smeta dəyişib. Sifarişçiyə yeni versiya hazırlayın.</p>@endif
@if ($check)@include('check.note')@endif
<dl class="sums"><div><dt>Satış dəyəri</dt><dd>{{ azn($total->sale) }} AZN</dd></div>
@if ($previous)<div><dt>Versiya {{ $previous->version }} ilə fərq</dt><dd>{{ $change->isPositive() ? '+' : '' }}{{ azn($change) }} AZN</dd></div>@endif
@if ($costs)<div><dt>Plan maya dəyəri</dt><dd>{{ azn($total->cost) }} AZN</dd></div>
<div><dt>Plan mənfəəti</dt><dd class="{{ $total->profit->isNegative() ? 'loss' : '' }}">{{ azn($total->profit) }} AZN</dd></div>
<div><dt>Marja (mənfəət ÷ satış)</dt><dd>{{ $total->margin() === null ? '–' : azn($total->margin()).'%' }}</dd></div>@endif</dl>
@if ($costs && $check)@include('check.included')@endif

@if ($total->unpriced)<p class="note warning">{{ $total->unpriced }} mövqenin satış qiyməti yoxdur, satış dəyərinə{{ $costs ? ' və mənfəətə' : '' }} daxil edilməyib. @if ($edits)<button class="link" form="qiymetler" name="action" value="missing">Onları göstər</button>@else<a href="{{ route('offers.show', [$offer->id, 'natamam' => 1]) }}">Onları göstər</a>@endif</p>@endif
@if ($costs && $total->incomplete)<p class="note warning">Natamam hesab: {{ $total->incomplete }} mövqenin alış və ya işçilik qiyməti məlum deyil. Onlar maya dəyərinə və mənfəətə daxil edilməyib.</p>@endif

@if ($open && $offer->status === 'sent')@if ($user->isDirector())<div class="actions"><form method="post" action="{{ route('offers.approve', $offer->id) }}">@csrf<input type="hidden" name="version" value="{{ $whole }}"><button class="btn">Təklifi təsdiqlə</button></form>
@include('partials.danger', ['bag' => 'geri', 'action' => route('offers.back', $offer->id), 'text' => 'Geri qaytar', 'question' => 'Nəyi düzəltmək lazımdır? Müəllif bunu görəcək.', 'yes' => 'Bəli, geri qaytar'])</div>
@else<p class="note">Rəhbərin təsdiqi gözlənilir. Təsdiqdən sonra təklifi Excel-də və ya PDF-də götürmək olacaq.</p>@endif @endif
@if ($offer->isApproved())<div class="actions"><a class="btn {{ $offer->submitted_on || ! $open ? 'quiet' : '' }}" href="{{ route('offers.excel', $offer->id) }}">Excel yüklə</a><a class="btn quiet" href="{{ route('offers.print', $offer->id) }}">Çap et və ya PDF</a>
@if ($open && $offer->submitted_on && $user->editsProjects())<a class="btn" href="{{ route('tenders.outcome', $project->id) }}">Nəticəni yaz</a>@endif</div>
@if ($open && $user->editsProjects())@if ($offer->submitted_on)<div class="actions" style="margin-top:12px">@include('partials.danger', ['bag' => 'teqdim', 'action' => route('offers.takeback', $offer->id), 'text' => 'Təqdim qeydini sil', 'question' => 'Təklif sifarişçiyə verilməyib və ya gün səhvdir? Səbəbi yazın.', 'yes' => 'Bəli, qeydi sil'])</div>
@else<form class="narrow left" style="margin-top:24px" method="post" action="{{ route('offers.submit', $offer->id) }}">@csrf
@include('partials.input', ['name' => 'submitted_on', 'label' => 'Sifarişçiyə hansı gün təqdim edilib?', 'type' => 'date', 'value' => today()->format('Y-m-d'), 'extra' => ['max' => today()->format('Y-m-d')]])
<button class="btn quiet">Təqdim edildi</button></form>@endif @endif @endif

<section><h2>Mövqelər</h2>
@if ($edits)<form id="qiymetler" method="post" action="{{ route('offers.save', $offer->id) }}">@csrf
<button class="first" name="action" value="keep" tabindex="-1" aria-hidden="true">Yadda saxla</button>
<input type="hidden" name="version" value="{{ $shown }}"><input type="hidden" name="sehife" value="{{ $lines->currentPage() }}">
@foreach ($filter as $key => $chosen)<input type="hidden" name="{{ $key }}" value="{{ $chosen }}">@endforeach
@if ($errors->has('rows.*'))<p class="note error" role="alert">Qırmızı xanaları düzəldin.</p>@endif @endif
@if ($lines->hasPages() || $found < $total->count || $total->count > 10) @include('partials.filter', ['saves' => $edits, 'only' => $total->unpriced || isset($filter['natamam']) ? 'Yalnız satış qiyməti olmayanlar' : null])@endif
<p class="hint">{{ $found }} mövqe @if ($lines->hasPages() && $lines->isNotEmpty())(burada {{ $lines->firstItem() }}–{{ $lines->lastItem() }})@endif</p>
@if ($lines->isEmpty())<p class="empty">{{ $filter === ['natamam' => '1'] ? 'Bütün mövqelərin satış qiyməti yazılıb.' : 'Uyğun mövqe tapılmadı.' }}</p>@endif
@if ($edits && $costs && $lines->isNotEmpty())<details class="more" @if ($errors->hasAny(['way', 'more'])) open @endif><summary class="btn quiet">Qiymətləri maya dəyərindən hesabla</summary><div class="narrow left" style="margin-bottom:0">
@include('partials.input', ['name' => 'way', 'label' => 'Necə hesablansın?', 'options' => App\Http\Controllers\OfferController::WAYS])
@include('partials.input', ['name' => 'more', 'label' => 'Nə qədər əlavə olunsun?', 'optional' => true, 'extra' => ['inputmode' => 'decimal', 'autocomplete' => 'off'], 'hint' => 'Məsələn: alış 12, işçilik 5, əlavə 5 AZN. Satış qiyməti 22 olacaq.'])
<p class="hint">{{ $filter ? "Seçilmiş {$found} mövqeyə" : "Bütün {$found} mövqeyə" }} tətbiq olunur. Onların indiki satış qiyməti əvəz olunacaq.</p>
<button class="btn quiet" name="action" value="count">Hesabla</button></div></details>@endif
@if ($lines->isNotEmpty())<table class="grid" style="margin-top:14px"><thead><tr><th>Kod</th><th>Ad</th><th class="n">Miqdar</th>@if ($costs)<th class="n">Vahid maya</th>@endif<th class="n">Satış qiyməti</th><th class="n">Məbləğ</th>@if ($costs)<th class="n">Mənfəət</th>@endif</tr></thead><tbody>
@foreach ($lines as $line)@php($sum = $line->saleTotal())<tr>
<td class="code">{{ $line->code() }}</td><td class="what"><strong>{{ $line->name }}</strong><span class="hint">{{ collect([$line->section, $line->spec])->filter()->implode(', ') }}</span></td>
<td class="n" data-l="Miqdar">{{ qty($line->quantity) }} {{ $line->unit }}</td>
@if ($costs)@php($cost = $line->unitCost())<td class="n" data-l="Vahid maya">@if ($cost === null)<span class="unknown">məlum deyil</span>@else{{ price($cost) }}@endif</td>@endif
@if ($edits)<td class="n edit">@include('partials.cell', ['key' => "rows.{$line->id}", 'label' => "1 {$line->unit} üçün satış qiyməti, AZN", 'value' => box($line->sale_price)])</td>
@else<td class="n" data-l="Satış qiyməti">@if ($line->sale_price === null)<span class="unknown">yazılmayıb</span>@else{{ price($line->sale_price) }}@endif</td>@endif
<td class="n" data-l="Məbləğ">@if ($sum === null)<span class="unknown">qiymət yoxdur</span>@else{{ azn($sum) }}@endif</td>
@if ($costs)@php($profit = $line->profit())<td class="n {{ $profit?->isNegative() ? 'loss' : '' }}" data-l="Mənfəət">@if ($profit === null)<span class="unknown">natamam</span>@else{{ azn($profit) }}@endif</td>@endif
</tr>@endforeach</tbody></table>@endif
@include('partials.pages', ['list' => $lines, 'back' => 'Əvvəlki səhifə', 'next' => 'Növbəti səhifə', 'saves' => $edits])
@if ($edits)<div class="actions" style="margin-top:20px"><button class="btn" name="action" value="send">Təsdiqə göndər</button><button class="btn quiet" name="action" value="keep">Yadda saxla</button></div></form>@endif</section>
@if ($edits)<hr>@include('partials.danger', ['bag' => 'sil', 'action' => route('offers.drop', $offer->id), 'text' => 'Bu versiyanı sil', 'question' => 'Yazdığınız qiymətlər silinəcək. Smeta və əvvəlki versiyalar qalacaq.', 'yes' => 'Bəli, sil', 'deletes' => true])@endif
@endsection
