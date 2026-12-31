@extends('layout')
@section('title', 'İstirahət günləri')
@section('content')
@php($first = $errors->keys()[0] ?? null)
<div class="narrow left"><p class="crumb"><a href="{{ route('control') }}">Nəzarət</a></p><h1>İstirahət günləri</h1>
<p>Bayramda bütün şirkət istirahət edir, məzuniyyətdə və xəstəlikdə isə bir adam. Bu günlərə görə aylıq maaşdan heç nə çıxılmır və gündəlik hesabat gözlənilmir. Bazar günlərini yazmaq lazım deyil.</p>
<form method="post" action="{{ route('days-off') }}">@csrf @include('partials.once')
<fieldset class="field @error('kind') bad @enderror"><legend>Nədir?</legend><div class="choices">@foreach (App\Models\DayOff::KINDS as $kind => $called)<label class="check"><input type="radio" name="kind" value="{{ $kind }}" required @checked(old('kind') === $kind) @if ($first === 'kind' && $loop->first) autofocus @endif> {{ $called }}</label>@endforeach</div>
@error('kind')<p class="wrong" role="alert">{{ $message }}</p>@enderror</fieldset>
<div class="field @error('whose') bad @enderror"><label for="whose">Kim istirahət edir?</label><select id="whose" name="whose" @if ($first === 'whose') autofocus @endif><option value="">Bütün şirkət</option>
@foreach ($whom as $group => $people)<optgroup label="{{ $group }}">@foreach ($people as $ref => $called)<option value="{{ $ref }}" @selected(old('whose') === $ref)>{{ $called }}</option>@endforeach</optgroup>@endforeach</select>
<div class="hint">Məzuniyyət və xəstəlik üçün adamı seçin.</div>@error('whose')<p class="wrong" role="alert">{{ $message }}</p>@enderror</div>
@include('partials.input', ['name' => 'starts_on', 'label' => 'İlk gün', 'type' => 'date'])
@include('partials.input', ['name' => 'ends_on', 'label' => 'Son gün', 'type' => 'date', 'optional' => true, 'hint' => 'Bir gündürsə, boş saxlayın.'])
@include('partials.input', ['name' => 'name', 'label' => 'Bayramın adı', 'optional' => true, 'hint' => 'Məsələn: Novruz bayramı', 'extra' => ['maxlength' => 150]])
<button class="btn">Yadda saxla</button></form></div>

<section id="siyahi"><h2>Bu gün və irəlidə</h2>@include('partials.said', ['at' => 'siyahi'])
@each('days-off.row', $coming, 'off')
@if ($coming->isEmpty())<p class="empty">{{ $past->isEmpty() ? 'Hələ istirahət günü yoxdur.' : 'Qarşıda istirahət günü yazılmayıb.' }} Bayramları əvvəlcədən yazın.</p>@endif
<p class="hint">İş qrafiki bu günləri nəzərə almır: orada iş günü bazar ertəsindən şənbəyə qədərdir.</p></section>
@if ($past->isNotEmpty())<section id="kecmis"><h2>Keçmiş günlər</h2>
@each('days-off.row', $past, 'off')
@include('partials.pages', ['list' => $past])</section>@endif
@endsection
