@extends('layout')
@section('title', 'Texnikanı düzəlt')
@section('content')
<div class="narrow"><p class="crumb"><a href="{{ route('deals.show', $deal->id) }}">{{ $deal->machine->title() }}</a></p>
<h1>Texnikanı düzəlt</h1><p class="hint">{{ $deal->said() }}. Növü və nömrəsi səhvdirsə, <a href="{{ route('machines.edit', $deal->machine_id) }}">kartını düzəldin</a>.</p>
<form method="post" action="{{ route('deals.edit', $deal->id) }}">@csrf @method('put')@include('partials.mark')
@if ($isTimed && $canDrop)<p class="note">Yazılan vaxt geri götürülüb, amma köhnə sənədlərdə qalır, ona görə kimin olduğu və haqqın necə hesablandığı burada dəyişmir: {{ $deal->isOwn() ? 'bizimdir' : $deal->performer->name }}, {{ Str::lower($deal->kindName()) }}. Səhvdirsə, <a href="{{ route('deals.show', $deal->id) }}">texnikanın səhifəsində</a> “Sil” düyməsini basın və “Texnika gəldi” ilə yenidən yazın.</p>
@elseif ($isTimed)<p class="note">İşlədiyi vaxt artıq yazılıb, ona görə kimin olduğu və haqqın necə hesablandığı dəyişmir: {{ $deal->isOwn() ? 'bizimdir' : $deal->performer->name }}, {{ Str::lower($deal->kindName()) }}. Başqa cür razılaşmısınızsa, “Getdi” yazın və “Texnika gəldi” ilə yenidən başlayın.</p>
@else
@if ($isUsed)<p class="note">Bu layihədə {{ $deal->performer->name }} üçün ödəniş yazılıb, ona görə texnikanın kimin olduğu dəyişmir. Səhvdirsə, əvvəlcə ödənişi geri alın.</p>
@else @include('machines.whose', ['chosen' => $deal->isOwn() ? 'own' : $deal->performer_id, 'isOurs' => true])@endif
@include('partials.input', ['name' => 'way', 'label' => 'Haqqı necə hesablanır?', 'value' => $deal->kind, 'options' => collect($deal::OF_MACHINES)->map(fn ($unit, $kind) => $deal::KINDS[$kind])->all(), 'hint' => implode(' ', array_filter([$isPriced ? 'Başqa cür seçsəniz, köhnə qiymət silinir: yenisini maliyyə əməkdaşı və ya şirkət rəhbəri yazacaq.' : null, $isUsed ? null : 'Bizim texnikada yalnız vaxt yazılır.'])) ?: null])@endif
@include('partials.input', ['name' => 'site_id', 'label' => 'Hansı binada işləyir?', 'value' => $deal->site_id, 'options' => ['' => $deal::EVERYWHERE] + $sites->mapWithKeys(fn ($site) => [$site->id => "{$site->code} {$site->name}"])->all()])
@include('partials.input', ['name' => 'came_on', 'label' => 'Hansı gün gəlib?', 'type' => 'date', 'value' => $deal->starts_on->format('Y-m-d'), 'extra' => ['max' => today()->format('Y-m-d')]])
@include('partials.input', ['name' => 'came_at', 'label' => 'Saat neçədə gəlib?', 'type' => 'time', 'value' => $deal->came_time])
@include('partials.input', ['name' => 'gone_on', 'label' => 'Hansı gün gedib?', 'type' => 'date', 'optional' => true, 'value' => $deal->ends_on?->format('Y-m-d'), 'extra' => ['max' => today()->format('Y-m-d')], 'hint' => 'Hələ buradadırsa, bu iki xananı boş saxlayın.'])
@include('partials.input', ['name' => 'gone_at', 'label' => 'Saat neçədə gedib?', 'type' => 'time', 'optional' => true, 'value' => $deal->gone_time])
@include('machines.more', ['hasPrice' => ! $isTimed || ! $deal->isOwn()])
@include('machines.elsewhere')
<div class="actions"><button class="btn">Yadda saxla</button><a class="btn quiet" href="{{ route('deals.show', $deal->id) }}">Geri</a></div></form></div>
@endsection
