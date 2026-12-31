@extends('layout')
@section('title', 'Sifarişçiyə göndər')
@section('content')
<p class="crumb"><a href="{{ route('changes.show', $change->id) }}">{{ $change->title() }}</a></p>
<h1>Sifarişçiyə göndər</h1>
{{-- What is not ready is not shown either: the sum on the sheet would not be true. --}}
@if ($check->touched() || $check->problems())@include('changes.problems')
<p><a class="btn quiet" href="{{ route('changes.show', $change->id) }}">Sorğuya qayıt</a></p>
@else<p>Sifarişçi bu vərəqi öz kabinetində oxuyacaq və “Razıyam” və ya “Razı deyiləm” cavabını verəcək. Göndəriləndən sonra rəqəmlər dəyişmir: onları dəyişmək üçün sorğunu yenidən hesablamaq lazım olacaq.</p>
@if ($sums->isRefused())@php($said = $sums->answer())<p class="note warning">Sifarişçi bu rəqəmlərə razılıq verməyib: {{ $said->answeredText() }}.@if ($said->comment) “{{ $said->comment }}”@endif Vərəqi göndərsəniz, ondan eyni şeyi bir də soruşacaqsınız.</p>@endif
@include('changes.who')
<section class="choice" style="margin-top:22px"><h3>Müqavilə dəyişikliyi № {{ $change->number }}</h3>@include('changes.sheet')</section>
<form method="post" action="{{ route('changes.send', $change->id) }}">@csrf @include('partials.once')@include('partials.mark', ['version' => $check->mark()])
@if ($change->attachments->isNotEmpty())@php([$photos, $papers] = $change->attachments->partition(fn ($file) => $file->mime === 'image/jpeg'))
<section style="margin-top:28px"><h2>Sifarişçi hansı faylları görsün?</h2><p>İşarələmədiyiniz faylı sifarişçi görmür. Əvvəlcə faylı açıb baxın: orada alış qiyməti olmamalıdır.</p>
@if ($photos->isNotEmpty())<ul class="album">@foreach ($photos as $file)<li><a href="{{ route('files.show', $file->id) }}" target="_blank" rel="noopener"><img src="{{ route('files.tile', $file->id) }}" alt="Foto {{ $loop->iteration }}: {{ $file->original_name }}" loading="lazy"></a>@include('changes.tick')</li>@endforeach</ul>@endif
@foreach ($papers as $file)<div class="row"><strong><a href="{{ route('files.show', $file->id) }}" target="_blank" rel="noopener">{{ $file->original_name }}</a></strong><span class="hint">{{ $file->user->full_name }}, {{ $file->created_at->format('d.m.Y') }}</span>@include('changes.tick')</div>@endforeach</section>@endif
<div class="narrow left" style="margin-top:28px">@include('partials.input', ['name' => 'answer_by', 'label' => 'Cavab hansı günə qədər lazımdır?', 'type' => 'date', 'value' => $answerBy, 'extra' => ['min' => today()->format('Y-m-d')], 'hint' => 'Sifarişçiyə 7, 3 və 1 gün qalanda, həmin gün və sonra hər gün xatırladılacaq.'])
<button class="btn">Göndər</button></div></form>@endif
@endsection
