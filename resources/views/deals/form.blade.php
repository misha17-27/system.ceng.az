@extends('layout')
@php([$isNew, $isKnown, $writesPrice] = [! $deal->exists, $deal->exists && $deal->isUnknown(), auth()->user()->editsPrices()])
@section('title', $isNew || $isKnown ? 'Razılaşma yaz' : 'Razılaşmanı düzəlt')
@section('content')
@php([$rate, $place] = [$deal->rates->first(), $line?->site->code === App\Models\Site::GENERAL ? null : $line?->site])
@php($again = fn (array $more = []) => $isNew ? route('deals.create', [$project->id, ...$more]) : route('deals.edit', [$deal->id, ...$more]))
<div class="narrow"><p class="crumb">@if ($isNew)<a href="{{ route('deals', $project->id) }}">Ustalar və texnika</a>@else<a href="{{ route('deals.show', $deal->id) }}">{{ $deal->performer->name }}</a>@endif</p>
<h1>{{ $isNew || $isKnown ? 'Razılaşma yaz' : 'Razılaşmanı düzəlt' }}</h1>
<dl class="facts"><div><dt>Haqqı necə hesablanır?</dt><dd>{{ $deal::KINDS[$kind] }}. <a href="{{ $isNew ? route('deals.create', $project->id) : route('deals.edit', [$deal->id, 'nov' => 'sec']) }}">Dəyiş</a></dd></div>
@if (in_array($kind, ['volume', 'fixed'], true))@php($pick = route('deals.line', [$project->id, 'nov' => $word, ...$isNew ? [] : ['razilasma' => $deal->id]]))<div><dt>Smetanın hansı işi?</dt><dd>@if ($line)<span class="code">{{ $line->code() }}</span> {{ $line->name }}@if ($line->isRemoved()) <span class="partial">smetadan çıxarılıb</span>@endif
<br><a href="{{ $pick }}">Başqa iş seç</a>@if ($kind === 'fixed') <span class="hint">və ya</span> <a href="{{ $again(['nov' => $word, 'movqe' => 'yox']) }}">iş smetada yoxdur</a>@endif @else Smetada yoxdur. <a href="{{ $pick }}">Smetadan seç</a>@endif</dd></div>@endif
@if ($place)<div><dt>Bina</dt><dd>{{ $place->code }} {{ $place->name }}</dd></div>@endif
@if ($isKnown)<div><dt>Kiminlə?</dt><dd>{{ $deal->performer->said() }}</dd></div>@endif</dl>
<form method="post" action="{{ $again() }}">@csrf @if ($isNew)@include('partials.once')@else @method('put')@include('partials.mark')@endif
<input type="hidden" name="nov" value="{{ $word }}">@if (in_array($kind, ['volume', 'fixed'], true))<input type="hidden" name="movqe" value="{{ $line?->ref() ?? 'yox' }}">@endif

@unless ($isKnown)@include('deals.whom', ['chosen' => $deal->performer_id])@endunless
@include('partials.input', ['name' => 'title', 'label' => 'Nə iş görür?', 'value' => $deal->title, 'optional' => $kind !== 'fixed', 'extra' => ['maxlength' => 300, 'placeholder' => $kind === 'fixed' ? 'Məsələn: darvazanın quraşdırılması' : ''], ...$line && $kind === 'volume' ? ['hint' => 'Boş qalsa, smetadakı ad yazılacaq.'] : []])
@unless ($place)@include('partials.input', ['name' => 'site_id', 'label' => 'Hansı binada?', 'value' => $deal->site_id, 'options' => ['' => $deal::EVERYWHERE] + $sites->mapWithKeys(fn ($site) => [$site->id => "{$site->code} {$site->name}"])->all()])@endunless
@include('partials.input', ['name' => 'starts_on', 'label' => 'İlk iş günü', 'type' => 'date', 'value' => ($deal->starts_on ?? today())->format('Y-m-d')])
@if ($isKnown || ! $isNew && $deal->ends_on)@include('partials.input', ['name' => 'ends_on', 'label' => 'Son iş günü', 'type' => 'date', 'optional' => true, 'value' => $deal->ends_on?->format('Y-m-d'), 'hint' => 'Hələ işləyirsə, boş saxlayın.'])@endif

@if ($kind === 'month')<fieldset class="field"><legend>Natamam ay necə hesablanır?</legend>@foreach (['workdays' => 'gəlmədiyi iş günləri çıxılır', 'calendar' => 'ayın bütün günlərinə bölünür, gəlib-gəlməməsi nəzərə alınmır'] as $rule => $about)<label class="check"><input type="radio" name="month_rule" value="{{ $rule }}" @checked(old('month_rule', $deal->month_rule ?? 'workdays') === $rule)> <span>{{ $deal::MONTH_RULES[$rule] }}: <span class="hint">{{ $about }}</span></span></label>@endforeach</fieldset>@endif
@if ($kind === 'volume')
@include('partials.input', ['name' => 'unit', 'label' => 'Ölçü vahidi', 'value' => $deal->unit ?? $line->unit, 'extra' => ['maxlength' => 20], 'hint' => "Smetada: {$line->unit}. Başqa vahid yazsanız, həcm hesabatla tutuşdurulmayacaq."])
@include('partials.input', ['name' => 'quantity', 'label' => 'Razılaşılan həcm', 'optional' => true, 'value' => $isNew || $isKnown ? ($others->isEmpty() ? box($line->plan()) : '') : ($deal->quantity === null ? '' : box($deal->quantity)), 'extra' => ['inputmode' => 'decimal', 'autocomplete' => 'off'], 'hint' => 'Smetada: '.qty($line->plan())." {$line->unit}. Bilmirsinizsə, boş saxlayın: haqq hesabatda qəbul edilən həcmə görə hesablanır."])
@if ($others->isNotEmpty())@php($asked = old('job', $deal->isCompared() ? ($others->has($deal->job_id) ? $deal->job_id : 'other') : ''))<fieldset class="field @error('job') bad @enderror"><legend>Bu iş üzrə artıq razılaşma var. Bu həmin işdir?</legend>
@foreach ($others as $job => $same)<label class="check"><input type="radio" name="job" value="{{ $job }}" @checked((string) $asked === (string) $job)> <span>Eyni işi bölüşürlər: {{ $same->pluck('performer.name')->unique()->implode(', ') }}@if ($same->first()->title) <span class="hint">{{ $same->first()->title }}</span>@endif</span></label>@endforeach
<label class="check"><input type="radio" name="job" value="other" @checked($asked === 'other')> Başqa işdir</label><p class="hint">Eyni işi bölüşənlərə birlikdə qəbul edilən həcmdən çox hesablanmır.</p>
@error('job')<p class="wrong" role="alert">{{ $message }}</p>@enderror</fieldset>@endif
@php($settled = Brick\Math\BigDecimal::of($deal->settled_quantity))<details class="more" style="margin:0 0 18px" @if ($settled->isPositive() || $errors->has('settled_quantity')) open @endif><summary class="btn quiet">Bir hissəsi əvvəl hesablaşılıb?</summary>
@include('partials.input', ['name' => 'settled_quantity', 'label' => 'Əvvəl hesablaşılan həcm', 'optional' => true, 'value' => $settled->isPositive() ? box($settled) : '', 'extra' => ['inputmode' => 'decimal', 'autocomplete' => 'off'], 'hint' => 'Bu həcm üçün haqq bir daha hesablanmayacaq: əvvəl ödənilib və ya öz işçilərimiz görüb. Məsələn, 75 m² üçün pul əvvəl verilibsə, 75 yazın.'])</details>@endif

@if ($writesPrice)@include('partials.input', ['name' => 'price', 'label' => $deal::PRICES[$kind].', AZN', 'optional' => true, 'value' => $rate ? box($rate->price) : '', 'extra' => ['inputmode' => 'decimal', 'autocomplete' => 'off'], 'hint' => implode(' ', array_filter([
    $kind === 'volume' && auth()->user()->seesCosts() && $line->labor_price !== null ? 'Smetada bu işin qiyməti: '.price($line->labor_price)." AZN, 1 {$line->unit} üçün." : null, $kind === 'day' ? 'Briqadada bir nəfər üçün.' : null, 'Hələ bilmirsinizsə, boş saxlayın: məbləğ “məlum deyil” qalacaq.']))])
@else<p class="note">Qiyməti maliyyəçi və ya şirkət rəhbəri yazacaq.</p>@endif
@if ($kind === 'fixed')@php($typed = old('lines', []))@php($rows = max(count(is_array($typed) ? $typed : []), min(20, $deal->stages->count() + 4)))
<details class="more" style="margin:0 0 18px" @if ($deal->stages->isNotEmpty() || $errors->hasAny(['stages', 'lines.*'])) open @endif><summary class="btn quiet">Mərhələlərlə ödənilir?</summary><p class="hint">Hər mərhələ bitəndə öz məbləği hesablanır. Mərhələlərin cəmi bütün işin məbləğinə bərabər olmalıdır. Artıq sətirləri boş saxlayın.</p>
@error('stages')<p class="wrong" role="alert">{{ $message }}</p>@enderror
@for ($at = 0; $at < $rows; $at++)@php($stage = $deal->stages->get($at))<div class="also">@include('partials.cell', ['key' => "lines.{$at}.name", 'label' => 'Mərhələ '.($at + 1), 'value' => $stage?->name, 'most' => 200, 'number' => false])
@if ($writesPrice)@include('partials.cell', ['key' => "lines.{$at}.amount", 'label' => 'Məbləğ, AZN', 'value' => $stage?->amount === null ? '' : box($stage->amount), 'most' => 20, 'number' => true])@endif</div>@endfor</details>@endif

@include('partials.input', ['name' => 'responsible_id', 'label' => 'Bizdən kim cavab verir?', 'value' => $responsible, 'options' => ['' => 'Seçin'] + $people->mapWithKeys(fn ($person) => [$person->id => "{$person->full_name}, {$person->roleNames()}"])->all()])
<div class="actions"><button class="btn">{{ $isNew || $isKnown ? 'Razılaşmanı yaz' : 'Yadda saxla' }}</button><a class="btn quiet" href="{{ $isNew ? route('deals', $project->id) : route('deals.show', $deal->id) }}">Geri</a></div></form></div>
@endsection
