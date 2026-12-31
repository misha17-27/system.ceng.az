@extends('layout')
@section('title', 'Smeta '.$estimate->number)
@section('content')
@php($sale = auth()->user()->seesSale())
@php($costs = auth()->user()->seesCosts())
@php($work = $types && ! $version)
<p class="crumb"><a href="{{ $version ? route('estimates.show', $estimate->id) : $project->url() }}">{{ $version ? "Smeta {$estimate->number}" : $project->title() }}</a></p>
@php($shown = $version ?? $estimate)
<div class="head"><div><h1>Smeta {{ $estimate->number }}</h1><p class="hint">{{ collect([$shown->dated_on?->format('d.m.Y'), $estimate->vat])->filter()->implode(', ') }}. {{ ['contract' => 'Müqaviləni yazdı', 'change' => 'Dəyişikliyi təsdiqlədi'][$shown->origin] ?? ($shown->file === '' ? 'Yazdı' : 'Yüklədi') }}: {{ $estimate->authorOf($shown->version)->full_name }}</p></div>
<div class="actions">@if ($work)<a class="btn" href="{{ route('estimates.line', $estimate->id) }}">Mövqe əlavə et</a>@endif @if ($renews)<a class="btn quiet" href="{{ route('estimates.renew', $estimate->id) }}">Yeni versiya</a>@endif
@unless ($version) @can('import-estimates')<a class="btn quiet" href="{{ route('estimates.prices', $estimate->id) }}">Alış və işçilik</a>@endcan @endunless
{{-- A change of the contract has no file of its own: the last one has other volumes. --}}
@if ($costs && $shown->file !== '' && $shown->origin !== 'change')<a class="btn quiet" href="{{ route('estimates.file', $version ? [$estimate->id, $version->version] : $estimate->id) }}">Excel faylı</a>@endif
@if ($work)<a class="btn quiet" href="{{ route('estimates.edit', $estimate->id) }}">Düzəliş et</a>@endif</div></div>
@if ($version)<p class="note warning">Bu, əvvəlki smetadır: {{ $version->name() }}. {{ $version->created_at->format('d.m.Y') }} tarixində onu yeni versiya əvəz edib.</p>
@elseif ($estimate->versions->isNotEmpty())<p class="hint">{{ $estimate->versionName() }}, {{ $estimate->versions->first()->created_at->format('d.m.Y') }}. Əvvəlkilər: @foreach ($estimate->versions as $old)<a href="{{ route('estimates.version', [$estimate->id, $old->version]) }}">{{ $old->name() }}</a>{{ $loop->last ? '' : ', ' }}@endforeach</p>@endif
@if ($shown->note)<p><strong>Nə dəyişib:</strong> @if ($change)<a href="{{ route('changes.show', $change->id) }}">{{ $shown->note }}</a>@else{{ $shown->note }}@endif</p>@endif
@if ($frozen && ! $version && ! $project->isClosed())<p class="hint">{{ $estimate::AGREED }} @if (auth()->user()->seesChanges())<a href="{{ route('changes', $project->id) }}">Müqavilə dəyişiklikləri</a>@endif</p>@endif
@if ($work && $total->count === 0 && $query === '' && $chosen === '')<p class="empty">Hələ mövqe yoxdur. “Mövqe əlavə et” düyməsini basın və ilk işi və ya materialı yazın.</p>
@else<form class="filter" method="get" role="search">
  <input name="q" value="{{ $query }}" placeholder="Ad, kod və ya marka" aria-label="Axtarış">
  <select name="site" aria-label="Bina"><option value="">Bütün binalar</option>@foreach ($sites as $site)<option value="{{ $site->code }}" @selected($site->code === $chosen)>{{ $site->code }} {{ $site->name }}</option>@endforeach</select>
  <button class="btn {{ $work ? 'quiet' : '' }}">Axtar</button>@if ($query !== '' || $chosen !== '')<a class="btn quiet" href="{{ url()->current() }}">Təmizlə</a>@endif
</form>
@if ($sale) @include('partials.totals') @endif
<p class="hint">{{ $total->count }} mövqe @if ($lines->hasPages() && $lines->isNotEmpty())(burada {{ $lines->firstItem() }}–{{ $lines->lastItem() }})@endif</p>
@if ($lines->isEmpty())<p class="empty">Uyğun mövqe tapılmadı.</p>@else
<table class="grid"><thead><tr><th>Kod</th><th>Ad</th><th class="n">Miqdar</th>@if ($sale)<th class="n">Satış</th>@endif @if ($costs)<th class="n">Alış</th><th class="n">İşçilik</th>@endif @if ($sale)<th class="n">Məbləğ</th>@endif @if ($costs)<th class="n">Mənfəət</th>@endif @if ($work)<th></th>@endif</tr></thead><tbody>
@foreach ($lines as $line)<tr>
<td class="code">{{ $line->code() }}</td>
<td class="what"><strong>{{ $line->name }}</strong><span class="hint">{{ collect([$line->section, $line->spec])->filter()->implode(', ') }}</span>@if ($costs && $line->note)<span class="hint">Qeyd: {{ $line->note }}</span>@endif</td>
<td class="n" data-l="Miqdar">{{ qty($line->quantity) }} {{ $line->unit }}</td>
@if ($sale)<td class="n" data-l="Satış">@if ($line->sale_price === null)<span class="unknown">yazılmayıb</span>@else{{ price($line->sale_price) }}@endif</td>@endif
@if ($costs)<td class="n" data-l="Alış">@if ($line->purchase_price === null)<span class="unknown">{{ $line->kind === 'work' ? '–' : 'məlum deyil' }}</span>@else{{ price($line->purchase_price) }}@endif</td>
<td class="n" data-l="İşçilik">@if ($line->labor_price === null)<span class="unknown">məlum deyil</span>@else{{ price($line->labor_price) }}@endif</td>@endif
@if ($sale)@php($sum = $line->saleTotal())<td class="n" data-l="Məbləğ">@if ($sum === null)<span class="unknown">qiymət yoxdur</span>@else{{ azn($sum) }}@endif</td>@endif
@if ($costs)@php($profit = $line->profit())<td class="n {{ $profit?->isNegative() ? 'loss' : '' }}" data-l="Mənfəət">@if ($profit === null)<span class="unknown">natamam</span>@else{{ azn($profit) }}@endif</td>@endif
@if ($work)<td><a class="btn quiet" href="{{ route('estimates.line.edit', [$estimate->id, $line->id]) }}" aria-label="{{ $line->code() }}: dəyiş">Dəyiş</a></td>@endif
</tr>@endforeach</tbody></table>
@include('partials.pages', ['list' => $lines, 'back' => 'Əvvəlki səhifə', 'next' => 'Növbəti səhifə'])@endif @endif
@if ($removed->isNotEmpty())<section id="cixan"><h2>Smetadan çıxarılan mövqelər</h2><p class="hint">Planda yoxdur. Onlar üzrə sifariş, qəbul və hesabatlar qalır.{{ $renews ? ($frozen ? ' Yenidən lazım olsalar, dəyişiklik sorğusu ilə qayıdırlar.' : ' Yeni versiyada yenə olsalar, hamısı ilə birlikdə geri qayıdacaqlar.') : '' }}</p>
@foreach ($removed as $line)<div class="row"><strong><span class="code">{{ $line->code() }}</span> {{ $line->name }}</strong><span class="hint">{{ qty($line->quantity) }} {{ $line->unit }}. Versiya {{ $line->removed_in }} ilə çıxarılıb</span>@if ($line->kind !== 'work' && ! $project->isTender() && auth()->user()->can('see-stock'))<a class="btn quiet" href="{{ route('stock.item', [$project->id, $line->ref()]) }}">Hərəkətlər</a>@endif</div>@endforeach
@include('partials.pages', ['list' => $removed, 'back' => 'Əvvəlki səhifə', 'next' => 'Növbəti səhifə'])</section>@endif
@if ($drops)<hr>@include('partials.danger', ['bag' => 'sil', 'action' => route('estimates.drop', $estimate->id), 'text' => 'Smetanı sil', 'question' => 'Smeta bütün mövqeləri ilə birlikdə silinəcək. Bunu geri qaytarmaq olmaz.'.($offered ? ' Təsdiqlənmiş təkliflər dəyişmir.' : '').($drawn ? ' Cizgilərdən yazılan həcmlər və qərarlar qalır, yeni smeta ilə yenidən müqayisə olunacaq.' : ''), 'yes' => 'Bəli, sil', 'deletes' => true])@endif
@endsection
