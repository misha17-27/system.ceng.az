@extends('layout')
@section('title', 'Siyahı ilə ödə')
@section('content')
{{-- The same page is printed for the signatures: on paper there are only those who get something, if anything is typed at all. --}}
@php([$works, $yes] = [$list->rows->isNotEmpty(), $advances === [] ? null : App\Support\Money\PayList::mark($advances)])
<p class="crumb noprint"><a href="{{ route('deals', $project->id) }}">Ustalar və texnika</a></p>
<h1 class="noprint">Siyahı ilə ödə</h1><h1 class="paper">Ödəniş siyahısı</h1><p>{{ $project->title() }}</p>
@if (! $works)<div class="empty"><h2>Ödəniləcək heç kim yoxdur</h2>{{ $project->isClosed() ? 'Layihə bağlanıb və heç kimə borc yoxdur.' : 'Bu gün layihədə işləyən və ya borcumuz olan adam burada görünür. Razılaşmanı layihə rəhbəri yazır.' }}</div>
@elseif (! $accounts)<p class="note warning">Ödəniş yazmaq üçün əvvəlcə kassa və ya bank hesabı açın.</p><a class="btn" href="{{ route('cash.account') }}">Hesab aç</a>
@else
<p class="hint noprint">Pul alan hər adamın qarşısında məbləği yazın. Boş xana: ona ödənilməyib.</p>
<form method="post" action="{{ route('payments.list', $project->id) }}" enctype="multipart/form-data">@csrf @include('partials.once') @include('partials.mark', ['version' => $list->version()])
<button class="first" name="action" value="count" tabindex="-1" aria-hidden="true">Cəmi</button>
<div class="actions noprint" style="margin-bottom:14px"><button class="btn quiet" name="action" value="fill">Borcları yaz</button><button class="btn quiet" type="button" onclick="print()">Çap et</button></div>
@error('rows')<p class="note error" role="alert">{{ $message }}</p>@enderror
@if ($errors->has('rows.*') && ! $errors->has('project'))<p class="note error" role="alert">Qırmızı xanaları düzəldin.</p>@endif
<table class="grid pays"><thead><tr><th class="what">Kim</th><th class="what">Nə iş görür?</th><th class="n">Borc, AZN</th><th class="n noprint">Avans, AZN</th><th><span class="noprint">Nə qədər ödənilib, AZN?</span><span class="paper">Məbləğ, AZN</span></th><th class="paper">İmza</th></tr></thead><tbody>
@php($names = App\Support\Labour\Performers::apart($list->rows->pluck('performer')))
@foreach ($list->rows as $who => $row)@php($person = $row->performer)<tr>
<td class="what"><strong><a href="{{ route('performers.show', $who) }}">{{ $names[$who] }}</a></strong><span class="hint">{{ collect([$person::KINDS[$person->kind], $person->speciality])->filter()->implode(', ') }}</span></td>
<td class="what">@foreach ($row->deals as $deal)<span>{{ $deal->work() }}</span>@endforeach</td>
<td class="n" data-l="Borc, AZN"><span><strong>{{ azn($row->sums->debt) }}</strong>@if ($row->beside['unpriced']) <span class="partial noprint">natamam</span>@endif @if ($row->beside['waiting'])<br><span class="hint noprint">gözləyir: {{ azn($row->sums->waiting) }}</span>@endif</span></td><td class="n noprint" data-l="Avans, AZN">{{ azn($row->sums->advance) }}</td>
<td class="edit">@include('partials.cell', ['key' => "rows.{$who}", 'label' => 'Nə qədər ödənilib, AZN?', 'value' => '', 'most' => 30, 'whose' => $names[$who]])</td><td class="paper"></td></tr>
@endforeach</tbody></table>
<div class="narrow left" style="margin-top:20px">
@if ($advances)<div class="field noprint @error('advance') bad @enderror">@error('advance')<p class="wrong" role="alert">{{ $message }}</p>@else<p class="hint">Borcdan çox yazılıb: {{ collect($advances)->map(fn ($more, $who) => $names[$who].' '.azn($more).' AZN')->implode(', ') }}.</p>@enderror<label class="check"><input type="checkbox" name="advance" value="{{ $yes }}" @checked(old('advance') === $yes) @error('advance') autofocus @enderror> <span>Bəli, cəmi {{ azn(App\Support\Money\Debts::sum($advances)) }} AZN avans verilir</span></label></div>@endif
<div class="noprint">@include('partials.input', ['name' => 'happened_on', 'label' => 'Nə vaxt ödənilib?', 'type' => 'date', 'value' => today()->format('Y-m-d'), 'extra' => ['max' => today()->format('Y-m-d')]])
@include('partials.input', ['name' => 'account_id', 'label' => 'Hansı hesabdan?', 'value' => count($accounts) === 1 ? array_key_first($accounts) : '', 'options' => ['' => 'Seçin'] + $accounts])
@include('payments.paper', ['label' => 'İmzalanmış siyahının fotosu'])
<button class="btn wide">Ödənişləri yaz</button></div>
{{-- A browser prints the box of the day in its own order of day and month. --}}
<p class="paper">Tarix: ______________________</p><p class="paper">Cəmi ödənilib: ______________________ AZN</p><p class="paper">Pulu verdi: ______________________</p></div></form>@endif
@endsection
