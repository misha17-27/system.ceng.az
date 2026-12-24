@extends('layout')
@section('title', 'Qrafikin versiyaları')
@section('content')
<p class="crumb"><a href="{{ route('schedule', $project->id) }}">İş qrafiki</a></p>
<h1>Qrafikin versiyaları</h1><p class="hint">{{ $project->title() }}</p>
@forelse ($versions as $version)<section><h2>Versiya {{ $version->number }}, {{ $version->created_at->format('d.m.Y H:i') }}</h2>
<p>Təsdiqləyib: {{ $version->user->full_name }}. {{ $version->reason ? "Səbəb: {$version->reason}." : 'İlkin plan.' }}@if ($version->ends_on) Qrafikin son günü: {{ $version->ends_on->format('d.m.Y') }}.@endif</p>
<details class="more"><summary class="btn quiet">Dəyişən işlər: {{ count($version->changes) }}</summary>
@foreach (array_slice($version->changes, 0, 200) as $change)<div class="row"><strong><span class="code">{{ $change['code'] }}</span> {{ $change['title'] }}</strong><span class="hint">@include('schedule.change')</span></div>@endforeach
@if (count($version->changes) > 200)<p class="hint">İlk 200 iş göstərilir.</p>@endif</details></section>
@empty<p class="empty">Qrafik hələ təsdiqlənməyib.</p>@endforelse
@include('partials.pages', ['list' => $versions, 'back' => 'Yeni versiyalar', 'next' => 'Köhnə versiyalar'])
@endsection
