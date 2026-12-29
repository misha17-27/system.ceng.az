@extends('layout')
@section('title', 'Razılaşmanı düzəlt')
@section('content')
<div class="narrow"><p class="crumb"><a href="{{ route('deals.show', $deal->id) }}">{{ $deal->performer->name }}</a></p>
<h1>Razılaşmanı düzəlt</h1><p class="hint">{{ $deal->said() }}. {{ $deal->kindName() }}, {{ $deal->days() }}.</p>
<p class="note">Bu razılaşma üzrə artıq hesabat, hesablama və ya ödəniş var, ona görə burada yalnız bunlar dəyişir. Başqa şey səhvdirsə, son iş gününü yazın və yeni razılaşma yazın.</p>
<form method="post" action="{{ route('deals.edit', $deal->id) }}">@csrf @method('put')@include('partials.mark')
@if ($deal->kind === 'volume')@include('partials.input', ['name' => 'quantity', 'label' => "Razılaşılan həcm, {$deal->unit}", 'optional' => $deal->isCompared(), 'value' => $deal->quantity === null ? '' : box($deal->quantity), 'extra' => ['inputmode' => 'decimal', 'autocomplete' => 'off']])
@include('partials.input', ['name' => 'settled_quantity', 'label' => "Əvvəl hesablaşılan həcm, {$deal->unit}", 'optional' => true, 'value' => box($deal->settled_quantity), 'extra' => ['inputmode' => 'decimal', 'autocomplete' => 'off'], 'hint' => 'Bu həcm üçün haqq hesablanmır: əvvəl ödənilib və ya öz işçilərimiz görüb.'])@endif
@include('partials.input', ['name' => 'responsible_id', 'label' => 'Bizdən kim cavab verir?', 'value' => $deal->responsible_id, 'options' => ['' => 'Seçin'] + $people->mapWithKeys(fn ($person) => [$person->id => "{$person->full_name}, {$person->roleNames()}"])->all()])
@include('partials.input', ['name' => 'ends_on', 'label' => 'Son iş günü', 'type' => 'date', 'optional' => true, 'value' => $deal->ends_on?->format('Y-m-d'), 'hint' => 'Hələ işləyirsə, boş saxlayın.'])
<div class="actions"><button class="btn">Yadda saxla</button><a class="btn quiet" href="{{ route('deals.show', $deal->id) }}">Geri</a></div></form>
@can('edit-wages')<p style="margin-top:20px"><a href="{{ route('deals.show', $deal->id) }}#qiymet">Qiyməti dəyiş</a></p>@endcan</div>
@endsection
