@extends('layout')
@section('title', 'Alış və işçilik qiymətləri')
@section('content')
<p class="crumb"><a href="{{ route('estimates.show', $estimate->id) }}">{{ $project->code }}, smeta {{ $estimate->number }}</a></p>
<h1>Alış və işçilik qiymətləri</h1>
<p class="hint">Bir vahidin plan qiymətləri, AZN. Boş xana “məlum deyil” deməkdir, sıfır isə pulsuz. Satış qiyməti bunlardan asılı deyil və dəyişmir.</p>
@if ($incomplete)<p class="note warning">{{ $incomplete }} mövqenin alış və ya işçilik qiyməti məlum deyil. Plan maya dəyəri və mənfəət natamamdır. <a href="{{ route('estimates.prices', [$estimate->id, 'natamam' => 1]) }}">Onları göstər</a></p>@endif
<form class="filter" method="get" role="search">
  <input name="q" value="{{ $filter['q'] ?? '' }}" placeholder="Ad, kod və ya marka" aria-label="Mövqe axtar">
  <select name="bina" aria-label="Bina"><option value="">Bütün binalar</option>@foreach ($sites as $site)<option value="{{ $site->code }}" @selected($site->code === ($filter['bina'] ?? ''))>{{ $site->code }} {{ $site->name }}</option>@endforeach</select>
  <button class="btn quiet">Göstər</button>@if ($filter)<a class="btn quiet" href="{{ route('estimates.prices', $estimate->id) }}">Təmizlə</a>@endif
  <label class="check"><input type="checkbox" name="natamam" value="1" @checked(isset($filter['natamam']))> <span>Yalnız qiyməti məlum olmayanlar</span></label>
</form>
<p class="hint">{{ $found }} mövqe @if ($lines->hasPages() && $lines->isNotEmpty())(burada {{ $lines->firstItem() }}–{{ $lines->lastItem() }})@endif</p>
@if ($lines->isEmpty())<p class="empty">{{ isset($filter['natamam']) ? 'Bütün qiymətlər yazılıb.' : 'Uyğun mövqe tapılmadı.' }}</p>@else
@if ($errors->has('lines.*'))<p class="note error" role="alert">Qırmızı xanaları düzəldin.</p>@endif
<form method="post" action="{{ route('estimates.prices', $estimate->id) }}">@csrf<input type="hidden" name="version" value="{{ $version }}"><input type="hidden" name="sehife" value="{{ $lines->currentPage() }}">
@foreach ($filter as $key => $value)<input type="hidden" name="{{ $key }}" value="{{ $value }}">@endforeach
<table class="grid"><thead><tr><th>Kod</th><th>Ad</th><th class="n">Miqdar</th><th class="n">Alış</th><th class="n">İşçilik</th><th class="n">Cəmi maya</th></tr></thead><tbody>
@foreach ($lines as $line)@php($cost = $line->costTotal())<tr>
<td class="code">{{ $line->code() }}</td><td class="what"><strong>{{ $line->name }}</strong><span class="hint">{{ collect([$line->section, $line->spec])->filter()->implode(', ') }}</span></td>
<td class="n" data-l="Miqdar">{{ qty($line->quantity) }} {{ $line->unit }}</td>
@if ($line->kind === 'work' && $line->purchase_price === null)<td class="n" data-l="Alış"><span class="hint">iş, material yoxdur</span></td>
@elseif ($edits)<td class="n edit">@include('partials.cell', ['key' => "lines.{$line->id}.purchase", 'label' => "Alış, 1 {$line->unit} üçün AZN", 'value' => box($line->purchase_price)])</td>
@else<td class="n" data-l="Alış">{{ $line->purchase_price === null ? 'məlum deyil' : azn($line->purchase_price) }}</td>@endif
@if ($edits)<td class="n edit">@include('partials.cell', ['key' => "lines.{$line->id}.labor", 'label' => "İşçilik, 1 {$line->unit} üçün AZN", 'value' => box($line->labor_price)])</td>
@else<td class="n" data-l="İşçilik">{{ $line->labor_price === null ? 'məlum deyil' : azn($line->labor_price) }}</td>@endif
<td class="n" data-l="Cəmi maya">@if ($cost === null)<span class="unknown">natamam</span>@else{{ azn($cost) }}@endif</td></tr>@endforeach</tbody></table>
@if ($edits)<div class="actions" style="margin-top:20px"><button class="btn">Yadda saxla</button></div>@endif</form>
@include('partials.pages', ['list' => $lines, 'back' => 'Əvvəlki səhifə', 'next' => 'Növbəti səhifə'])@endif
<section id="tarixce"><h2>Dəyişikliklərin tarixçəsi</h2>
@forelse ($changes as $change)<div class="row"><strong><span class="code">{{ $change->line->code() }}</span> {{ $change->line->name }}</strong><span class="hint">{{ $change->user->full_name }}, {{ $change->created_at->format('d.m.Y H:i') }}</span><b>{{ $change::FIELDS[$change->field] }}: {{ $change->old_price === null ? 'məlum deyil' : azn($change->old_price) }} → {{ $change->new_price === null ? 'məlum deyil' : azn($change->new_price) }}</b></div>
@empty<p class="empty">Qiymətlər hələ dəyişdirilməyib.</p>@endforelse
@include('partials.pages', ['list' => $changes])</section>
@endsection
