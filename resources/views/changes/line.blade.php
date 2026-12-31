@extends('layout')
@section('title', "{$change->title()}: {$line->code()}")
@section('content')
{{-- One line of the estimate: so much more or less of it, and perhaps another price. A line that was taken out can come back here. --}}
@php([$unit, $isGone, $isOut, $page] = [$line->unit, $line->isRemoved(), $said['isOut'] ?? false, route('changes.show', $change->id)])
@php($way = $said === null || $isOut ? null : ($said['quantity']->isZero() ? 'same' : ($said['quantity']->isPositive() ? 'more' : 'less')))
<p class="crumb"><a href="{{ $page }}">{{ $change->title() }}</a></p>
<h1><span class="code">{{ $line->code() }}</span> {{ $line->name }}</h1><p class="hint">{{ $line->chosenHint() }}</p>
<dl class="sums small"><div><dt>Müqavilədə</dt><dd>{{ $signed ? qty($signed[0])." {$unit}" : 'yoxdur' }}</dd></div><div><dt>İndi smetada</dt><dd>{{ $isGone ? 'yoxdur' : qty($line->plan())." {$unit}" }}</dd></div>
<div><dt>Görülüb</dt><dd>{{ qty($done) }} {{ $unit }}</dd></div><div><dt>Satış qiyməti</dt><dd>{{ $line->sale_price === null ? 'məlum deyil' : price($line->sale_price).' AZN' }}</dd></div></dl>
@foreach ($parts as $part)<p class="hint">Eyni iş başqa qiymətlə: <a href="{{ route('changes.line', [$change->id, 'movqe' => $part->id]) }}">{{ $part->code() }}</a>, {{ qty($part->plan()) }} {{ $part->unit }}{{ $part->sale_price === null ? '' : ', '.price($part->sale_price).' AZN' }}. Görülən iş hamısı üzrə birlikdə yoxlanılır.</p>@endforeach
@if ($others->isNotEmpty())<section><h2>Bu mövqe başqa açıq sorğularda da var</h2>
@foreach ($others as $other)<a class="row" href="{{ route('changes.show', $other->id) }}"><strong>{{ $other->title() }}</strong><span class="hint">{{ App\Support\Change\ChangeRows::words($other->lines) }}</span>@include('partials.status', ['status' => $other->status, 'names' => $other::STATUSES])</a>@endforeach
<p class="hint">Hər sorğu yalnız öz fərqini yazır, ona görə onlar bir-birinə mane olmur.</p></section>@endif
@if ($rows->isNotEmpty())<p class="note" style="margin-top:18px">Bu sorğuda yazılıb: <strong>{{ App\Support\Change\ChangeRows::words($rows) }}</strong>.</p>@endif
@foreach ($touched as $one)<p class="note error" role="alert">Sorğu hesablanandan sonra dəyişib. {{ $one }}. Yoxlayın və yenidən saxlayın.</p>@endforeach
<form class="narrow left" style="margin-top:22px" method="post" action="{{ route('changes.line', [$change->id, 'movqe' => $line->ref()]) }}">@csrf @include('partials.mark')
@if ($isGone)<input type="hidden" name="whole" value="1"><p class="note">Bu mövqe əvvəllər smetadan çıxarılıb. Onu qaytarmaq üçün həcmini və qiymətini yoxlayın.</p>
@include('partials.input', ['name' => 'quantity', 'label' => "Smetada nə qədər olacaq, {$unit}?", 'value' => box($said['quantity'] ?? $line->quantity), 'extra' => ['inputmode' => 'decimal', 'autocomplete' => 'off']])
@include('partials.input', ['name' => 'price', 'label' => "Satış qiyməti, 1 {$unit} üçün AZN", 'value' => box($said['price'] ?? $line->sale_price), 'extra' => ['inputmode' => 'decimal', 'autocomplete' => 'off'], 'hint' => 'Sifarişçi bunun üçün pul vermirsə, 0 yazın.'])
@else<fieldset class="field @error('way') bad @enderror"><legend>Həcm necə dəyişir?</legend>
@foreach (['more' => 'Artır', 'less' => 'Azalır', 'same' => 'Dəyişmir'] as $key => $word)<label class="check"><input type="radio" name="way" value="{{ $key }}" required @checked(old('way', $way) === $key)> {{ $word }}</label>@endforeach
@error('way')<p class="wrong" role="alert">{{ $message }}</p>@enderror</fieldset>
<div class="field @error('quantity') bad @enderror"><label for="quantity">Nə qədər, {{ $unit }}?</label>
<input id="quantity" name="quantity" value="{{ old('quantity', $way === null || $way === 'same' ? '' : box($said['quantity']->abs())) }}" inputmode="decimal" autocomplete="off" @error('quantity') autofocus @enderror>
<div class="hint">Yalnız fərqi yazın. Məsələn, {{ qty($line->plan()->plus(10)) }} {{ $unit }} olacaqsa, “Artır” seçin və 10 yazın.</div>
@error('quantity')<p class="wrong" role="alert">{{ $message }}</p>@enderror</div>
@include('partials.input', ['name' => 'price', 'label' => "Yeni satış qiyməti, 1 {$unit} üçün AZN", 'optional' => true, 'value' => box($said['price'] ?? null), 'extra' => ['inputmode' => 'decimal', 'autocomplete' => 'off'], 'hint' => 'Qiymət dəyişmirsə, boş saxlayın. Həcm artırsa, yeni qiymət yalnız əlavə hissəyə aid olur. Artmırsa, '.($done->isPositive() ? 'yalnız hələ görülməmiş işə.' : 'bütün mövqeyə.')])@endif
<div class="actions"><button class="btn">{{ $isGone ? 'Smetaya qaytar' : 'Yadda saxla' }}</button><a class="btn quiet" href="{{ $page }}">Geri</a></div></form>
@if ($rows->isNotEmpty() || ! $isGone)<hr>
@error('out')<p class="note error" role="alert">{{ $message }}</p>@enderror
<div class="actions">@if (! $isGone && ! $isOut && ! $isWorked)@include('partials.danger', ['bag' => 'cixar', 'action' => route('changes.line', [$change->id, 'movqe' => $line->ref(), 'cixar' => 1]), 'text' => 'Smetadan çıxar', 'question' => 'Bu mövqe artıq lazım deyil? Təsdiqdən sonra onun bütün həcmi ('.qty($line->plan())." {$unit}) smetadan çıxacaq.", 'yes' => 'Bəli, çıxar', 'noReason' => true, 'mark' => $version])@endif
@if ($rows->isNotEmpty())@include('partials.danger', ['bag' => 'sil', 'action' => route('changes.line.drop', [$change->id, $rows->first()->id]), 'text' => 'Sorğudan sil', 'question' => 'Bu mövqe haqqında yazılanlar sorğudan silinəcək. Smeta dəyişmir.', 'yes' => 'Bəli, sil', 'deletes' => true])@endif</div>
@if (! $isGone && $isWorked)<p class="hint">Bu mövqe üzrə iş görülüb və ya material işlənib, ona görə onu smetadan çıxarmaq olmaz. Lazımdırsa, həcmini azaldın.</p>@endif @endif
@endsection
