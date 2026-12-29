@extends('layout')
@php($new = ! $line->exists)
@php($found = $drawing->isVisit())
{{-- Whoever has not been told of a colleague yet, see partials/mark, deletes nothing either. --}}
@php($mark = $errors->any() && ! $errors->has('project') && old('version', $version) !== $version ? 'old' : $mark)
@php($what = $found ? ['İş', 'Aşkar edilən əlavə iş'] : ['Həcm', 'Smetada olmayan iş və ya material'])
@section('title', $new ? ($found ? 'Əlavə iş yaz' : 'Həcm əlavə et') : ($found ? 'Əlavə işi düzəlt' : 'Həcmi düzəlt'))
@section('content')
<div class="narrow"><p class="crumb"><a href="{{ $new && ! $found ? route('drawings.line', $drawing->id) : $drawing->url() }}">{{ $new && ! $found ? 'Başqa mövqe seç' : $drawing->title() }}</a></p>
<h1>{{ $work?->name ?? ($new ? $what[1] : $line->name) }}</h1>
@if ($found && $new)<p>Smetada nəzərdə tutulmayan, amma obyektdə görülməli olan işi yazın. O, smeta yoxlamasına sual kimi düşəcək.</p>@endif
@if ($work)<p class="hint"><span class="code">{{ $work->code() }}</span> {{ $work->hint() }}. Smetada: {{ qty($work->plan()) }} {{ $work->unit }}</p>@endif
@if ($known->isNotEmpty())<div class="note warning">Bu mövqe artıq yazılıb. Yazdığınız həcm onun üzərinə əlavə olunacaq.<ul>@foreach ($known->take(5) as $other)<li>{{ $other->source() }}: {{ $other->said() }}</li>@endforeach @if ($known->count() > 5)<li>və daha {{ $known->count() - 5 }}</li>@endif</ul></div>@endif
<form method="post" action="{{ $new ? route('drawings.line', $drawing->id) : route('drawings.line.edit', [$drawing->id, $line->id]) }}">@csrf
@if ($new)@include('partials.once')@else @method('put')@include('partials.mark')@endif
@if ($work)@if ($new)<input type="hidden" name="movqe" value="{{ $work->ref() }}">@endif
@else
@include('partials.input', ['name' => 'name', 'label' => $found ? 'Hansı iş?' : 'Ad', 'value' => $line->name, 'extra' => ['maxlength' => 300, 'placeholder' => $found ? 'Məsələn: köhnə hasarın sökülməsi' : 'Məsələn: hidroizolyasiya']])
@include('partials.input', ['name' => 'site_id', 'label' => 'Bina', 'value' => $line->site_id ?? $last?->site_id, 'options' => ['' => 'Seçin'] + $sites->mapWithKeys(fn ($site) => [$site->id => "{$site->code} {$site->name}"])->all()])
@endif
@include('partials.input', ['name' => 'quantity', 'label' => $found ? 'Həcmi nə qədərdir?' : 'Cizgidə nə qədərdir?', 'optional' => true, 'value' => box($line->quantity), 'extra' => ['inputmode' => 'decimal', 'autocomplete' => 'off'], 'hint' => $found ? 'Hələ bilinmirsə, boş saxlayın: sonra yaza bilərsiniz.' : 'Oxunmursa, boş saxlayın: sual açıq qalacaq.'.($work ? ' Cizgidə yoxdursa, 0 yazın.' : '')])
@include('partials.input', ['name' => 'unit', 'label' => 'Ölçü vahidi', 'value' => $line->unit ?? $work?->unit, 'extra' => ['maxlength' => 20], 'hint' => $work ? 'Cizgidəki vahid. Smetadakından fərqlidirsə, onu yazın.' : 'Məsələn: ədəd, m, m², kq'])
@include('partials.input', ['name' => 'place', 'label' => $found ? 'Harada?' : 'Vərəq və ya kod', 'optional' => true, 'value' => $line->place ?? ($found ? null : $last?->place), 'extra' => ['maxlength' => 60, 'placeholder' => $found ? 'Məsələn: şimal tərəf, girişin yanında' : 'Məsələn: AR-12, vərəq 3']])
<button class="btn wide">{{ $new ? 'Əlavə et' : 'Yadda saxla' }}</button></form>
@unless ($new)<hr>@if ($to = $line->planned())<p>{{ $line->is_part ? 'Bu, işin tərkibindədir' : 'Bu, smetanın mövqeyidir' }}: <span class="code">{{ $to->code() }}</span> {{ $to->name }}. Səhvdirsə, ayırın.</p>
<form method="post" action="{{ route('drawings.line.part', [$drawing->id, $line->id]) }}">@csrf<input type="hidden" name="version" value="{{ $mark }}"><button class="btn quiet">Bu mövqedən ayır</button></form><br>@endif
@include('partials.danger', ['bag' => 'sil', 'action' => route('drawings.line.edit', [$drawing->id, $line->id]), 'text' => "{$what[0]}i sil", 'question' => $found ? 'Bu iş baxışdan silinəcək. Onun üzrə qərar da silinəcək.' : 'Bu həcm sənəddən silinəcək.', 'yes' => 'Bəli, sil', 'deletes' => true, 'mark' => $mark])@endunless</div>
@endsection
