@extends('layout')
@php($new = ! $line->exists)
@section('title', $new ? 'Həcm əlavə et' : 'Həcmi düzəlt')
@section('content')
<div class="narrow"><p class="crumb"><a href="{{ $new ? route('drawings.line', $drawing->id) : route('drawings.show', $drawing->id) }}">{{ $new ? 'Başqa mövqe seç' : $drawing->title() }}</a></p>
<h1>{{ $work?->name ?? ($new ? 'Smetada olmayan iş və ya material' : $line->name) }}</h1>
@if ($work)<p class="hint"><span class="code">{{ $work->code() }}</span> {{ $work->hint() }}. Smetada: {{ qty($work->plan()) }} {{ $work->unit }}</p>@endif
@if ($known->isNotEmpty())<div class="note warning">Bu mövqe artıq yazılıb. Yazdığınız həcm onun üzərinə əlavə olunacaq.<ul>@foreach ($known->take(5) as $other)<li>{{ $other->source() }}: {{ $other->said() }}</li>@endforeach @if ($known->count() > 5)<li>və daha {{ $known->count() - 5 }}</li>@endif</ul></div>@endif
<form method="post" action="{{ $new ? route('drawings.line', $drawing->id) : route('drawings.line.edit', [$drawing->id, $line->id]) }}">@csrf
@if ($new)@include('partials.once')@else @method('put')<input type="hidden" name="version" value="{{ $version }}">@endif
@if ($work)@if ($new)<input type="hidden" name="movqe" value="{{ $work->ref() }}">@endif
@else
@include('partials.input', ['name' => 'name', 'label' => 'Ad', 'value' => $line->name, 'extra' => ['maxlength' => 300, 'placeholder' => 'Məsələn: hidroizolyasiya']])
@include('partials.input', ['name' => 'site_id', 'label' => 'Bina', 'value' => $line->site_id ?? $last?->site_id, 'options' => ['' => 'Seçin'] + $sites->mapWithKeys(fn ($site) => [$site->id => "{$site->code} {$site->name}"])->all()])
@endif
@include('partials.input', ['name' => 'quantity', 'label' => 'Cizgidə nə qədərdir?', 'optional' => true, 'value' => box($line->quantity), 'extra' => ['inputmode' => 'decimal', 'autocomplete' => 'off'], 'hint' => 'Oxunmursa, boş saxlayın: sual açıq qalacaq.'.($work ? ' Cizgidə yoxdursa, 0 yazın.' : '')])
@include('partials.input', ['name' => 'unit', 'label' => 'Ölçü vahidi', 'value' => $line->unit ?? $work?->unit, 'extra' => ['maxlength' => 20], 'hint' => $work ? 'Cizgidəki vahid. Smetadakından fərqlidirsə, onu yazın.' : 'Məsələn: ədəd, m, m², kq'])
@include('partials.input', ['name' => 'place', 'label' => 'Vərəq və ya kod', 'optional' => true, 'value' => $line->place ?? $last?->place, 'extra' => ['maxlength' => 60, 'placeholder' => 'Məsələn: AR-12, vərəq 3']])
<button class="btn wide">{{ $new ? 'Əlavə et' : 'Yadda saxla' }}</button></form>
@unless ($new)<hr>@if ($to = $line->planned())<p>{{ $line->is_part ? 'Bu, işin tərkibindədir' : 'Bu, smetanın mövqeyidir' }}: <span class="code">{{ $to->code() }}</span> {{ $to->name }}. Səhvdirsə, ayırın.</p>
<form method="post" action="{{ route('drawings.line.part', [$drawing->id, $line->id]) }}">@csrf<button class="btn quiet">Bu mövqedən ayır</button></form><br>@endif
@include('partials.danger', ['bag' => 'sil', 'action' => route('drawings.line.edit', [$drawing->id, $line->id]), 'text' => 'Həcmi sil', 'question' => 'Bu həcm sənəddən silinəcək.', 'yes' => 'Bəli, sil', 'deletes' => true])@endunless</div>
@endsection
