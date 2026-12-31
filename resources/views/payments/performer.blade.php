@extends('layout')
@section('title', 'Ustaya ödəniş')
@section('content')
@php([$plain, $isClosed] = [fn ($sum) => str_replace("\u{00A0}", '', azn($sum)), $project->isClosed()])
<div class="narrow"><p class="crumb"><a href="{{ route('payments.create') }}">Başqasını seç</a></p><h1><a href="{{ route('performers.show', $performer->id) }}">{{ $performer->name }}</a></h1><p class="hint">{{ $performer->trade() }}, {{ $project->title() }}</p>
<dl class="sums small"><div><dt>Borc</dt><dd>{{ azn($sums->debt) }} AZN</dd></div>@if ($sums->advance->isPositive())<div><dt>Avans</dt><dd>{{ azn($sums->advance) }} AZN</dd></div>@endif</dl>
{{-- Why the debt may be less than he says it is. --}}
@foreach (array_filter([
  $sums->waiting->isPositive() ? azn($sums->waiting).' AZN hesablanıb, amma hələ təsdiqlənməyib. Təsdiqlənəndə borca əlavə olunacaq.' : null,
  $sums->held->isPositive() ? azn($sums->held).' AZN borca daxil deyil: invoysda montajın qiyməti ayrıca yazılmayıb.' : null,
  $sums->unpriced ? 'Gördüyü işin bir hissəsinə qiymət yazılmayıb, ona görə borc natamamdır.' : null,
]) as $why)<p class="hint">{{ $why }}</p>@endforeach
@if ($isClosed && $sums->debt->isZero())<p class="note">Layihə bağlanıb və ona borc yoxdur.</p>
@elseif (! $accounts)<p class="note warning">Ödəniş yazmaq üçün əvvəlcə kassa və ya bank hesabı açın.</p><a class="btn wide" href="{{ route('cash.account') }}">Hesab aç</a>@else
<form method="post" action="{{ route('payments.create') }}" enctype="multipart/form-data">@csrf @include('partials.once')<input type="hidden" name="performer_id" value="{{ $performer->id }}"><input type="hidden" name="project_id" value="{{ $project->id }}">
@include('partials.input', ['name' => 'amount', 'label' => 'Nə qədər ödənilib, AZN?', 'value' => $sums->debt->isPositive() ? $plain($sums->debt) : '', 'hint' => $isClosed ? 'Layihə bağlanıb: yalnız borcu ödəmək olar.' : null, 'extra' => ['inputmode' => 'decimal', 'autocomplete' => 'off']])
@if ($more)<div class="field @error('advance') bad @enderror">@error('advance')<p class="wrong" role="alert">{{ $message }}</p>@else<p class="hint">Yazılan məbləğ borcdan çoxdur.</p>@enderror<label class="check"><input type="checkbox" name="advance" value="{{ $yes = App\Support\Money\PayList::mark([$performer->id => $more]) }}" @checked(old('advance') === $yes)> <span>Bəli, {{ azn($more) }} AZN avans verilir</span></label></div>@endif
@include('partials.input', ['name' => 'happened_on', 'label' => 'Nə vaxt ödənilib?', 'type' => 'date', 'value' => today()->format('Y-m-d'), 'hint' => null, 'extra' => ['max' => today()->format('Y-m-d')]])
@include('partials.input', ['name' => 'account_id', 'label' => 'Hansı hesabdan?', 'value' => count($accounts) === 1 ? array_key_first($accounts) : '', 'options' => ['' => 'Seçin'] + $accounts])
@include('partials.input', ['name' => 'document', 'label' => 'Sənədin nömrəsi', 'optional' => true, 'hint' => 'Məsələn: məxaric orderi № 12', 'extra' => ['maxlength' => 100]])
@include('payments.paper')
<button class="btn wide">Ödənişi yaz</button></form>@endif</div>
@endsection
