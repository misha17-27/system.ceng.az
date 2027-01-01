@extends('layout')
@section('title', 'Səsli köməkçi')
@section('content')
<div class="narrow left"><h1>Səsli köməkçi</h1>
<p>Claude proqramından səslə və ya yazı ilə soruşun, o, cavabı bu sistemdən götürəcək. Məsələn:</p>
<ul><li>«Layihələr nə vəziyyətdədir?»</li><li>«Anbarda nə qədər suvaq qalıb?»</li><li>«Hansı tapşırıqların vaxtı keçib?»</li>@can('see-workers')<li>«Bu gün kim işə gəlib?»</li>@endcan @can('see-approvals')<li>«Sifarişçidən hansı cavabı gözləyirik?»</li>@endcan @can('see-cash')<li>«Kimə nə qədər borcumuz var?»</li>@endcan</ul>
<p class="note">Köməkçi yalnız oxuyur, heç nəyi dəyişmir və sizə bağlı olan məlumatı görmür. Sualınız və sistemin cavabı Claude xidmətinə, xaricdəki serverlərə göndərilir.</p>
<h2>1. Açar yaradın</h2>
<p>Claude bu açarla sizin adınızdan soruşur. Açarı heç kimə verməyin.</p>
<form method="post" action="{{ route('assistant.store') }}">@csrf @include('partials.once')
@include('partials.input', ['name' => 'name', 'label' => 'Harada işlədəcəksiniz?', 'hint' => 'Məsələn: iş kompüteri və ya telefon.', 'extra' => ['maxlength' => 60, 'autocomplete' => 'off']])
@include('partials.input', ['name' => 'months', 'label' => 'Açar nə qədər işləsin?', 'options' => App\Models\AssistantKey::TERMS, 'value' => 3])
<button class="btn">Açar yarat</button></form></div>
<section id="qosulma"><h2>2. Claude proqramını qoşun</h2>
@include('assistant.steps')</section>
<section id="acarlar"><h2>Açarlarım</h2>
@include('partials.said', ['at' => 'acarlar'])
@forelse ($keys as $key)<div class="row"><strong>{{ $key->name }} <span class="code">…{{ $key->tail }}</span></strong>
<span class="hint">{{ $key->created_at->format('d.m.Y') }} – {{ $key->expires_at->format('d.m.Y') }}<br>{{ $key->last_used_at ? 'Son istifadə: '.$key->last_used_at->format('d.m.Y H:i') : 'Hələ istifadə edilməyib' }}</span>
@if ($key->isWorking())@include('partials.danger', ['bag' => "acar{$key->id}", 'action' => route('assistant.drop', $key->id), 'text' => 'Söndür', 'question' => 'Bu açarla qoşulan proqram daha cavab almayacaq.', 'yes' => 'Bəli, söndür', 'deletes' => true])
@else<span class="tag">{{ $key->revoked_at ? 'Söndürülüb' : 'Müddəti bitib' }}</span>@endif</div>
@empty<p class="empty">Hələ açar yoxdur. Yuxarıda birincisini yaradın.</p>@endforelse</section>
@endsection
