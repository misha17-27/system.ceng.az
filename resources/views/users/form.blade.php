@extends('layout')
@section('title', 'Əməkdaş')
@section('content')
@php($chosenRoles = old('roles', $person->exists ? $person->roles->pluck('role')->all() : []))
@php($had = old('had', $person->exists ? $person->memberProjects()->pluck('projects.id')->implode(',') : ''))
@php($chosenProjects = array_map(intval(...), old('_token') ? old('projects', []) : explode(',', $had)))
<div class="narrow"><p class="crumb"><a href="{{ route('users') }}">Əməkdaşlar</a></p><h1>{{ $person->full_name ?? 'Yeni əməkdaş' }}</h1>
<form method="post" action="{{ $person->exists ? route('users.update', $person) : route('users.store') }}">@csrf @if ($person->exists) @method('put')<input type="hidden" name="had_ticks" value="{{ old('had_ticks', $ticks) }}">@endif
@include('partials.input', ['name' => 'full_name', 'label' => 'Ad və soyad', 'value' => $person->full_name])
@include('partials.input', ['name' => 'username', 'label' => 'İstifadəçi adı', 'value' => $person->username, 'hint' => 'Giriş üçün, latın hərfləri ilə. Məsələn: elvin.m', 'extra' => ['autocapitalize' => 'none', 'autocomplete' => 'off']])
@include('partials.input', ['name' => 'phone', 'label' => 'Telefon', 'type' => 'tel', 'value' => $person->phone, 'optional' => true])
<div class="field @error('roles') bad @enderror"><fieldset><legend>Rollar</legend>
@foreach ($roles as $role)<label class="check"><input type="checkbox" name="roles[]" value="{{ $role->value }}" @checked(in_array($role->value, $chosenRoles, true))> <span>{{ $role->label() }}</span></label>@endforeach
</fieldset>@error('roles')<p class="wrong" role="alert">{{ $message }}</p>@enderror</div>
<div class="field"><fieldset><legend>Layihələr</legend><input type="hidden" name="had" value="{{ $had }}">
@forelse ($projects as $project)<label class="check"><input type="checkbox" name="projects[]" value="{{ $project->id }}" @checked(in_array($project->id, $chosenProjects, true))> <span>{{ $project->title() }}{{ $project->isTender() ? ' (tender)' : '' }}</span></label>@empty<p class="hint">Hələ layihə yoxdur.</p>@endforelse
</fieldset><div class="hint">Şirkət rəhbəri bütün layihələri görür.</div></div>
@can('direct')<div class="field"><label class="check"><input type="checkbox" name="can_view_costs" value="1" @checked(old('_token') ? old('can_view_costs') : $person->can_view_costs)> <span>Alış qiymətlərini və mənfəəti görür</span></label><div class="hint">Smeta mühəndisi smeta yükləmək və qiymət təklifi hazırlamaq üçün bu icazəni almalıdır.</div></div>
<div class="field"><label class="check"><input type="checkbox" name="can_use_assistant" value="1" @checked(old('_token') ? old('can_use_assistant') : $person->can_use_assistant)> <span>Səsli köməkçidən istifadə edir</span></label><div class="hint">Soruşduğu məlumat süni intellekt xidmətinə, xaricə göndərilir. Söndürsəniz, onun açarları dərhal dayanır.</div></div>@endcan
@if ($person->exists)<div class="field @error('is_active') bad @enderror"><label class="check"><input type="checkbox" name="is_active" value="1" @checked(old('_token') ? old('is_active') : $person->is_active)> <span>Hesab aktivdir</span></label><div class="hint">Söndürsəniz, əməkdaş dərhal sistemdən çıxarılır.</div>@error('is_active')<p class="wrong" role="alert">{{ $message }}</p>@enderror</div>@endif
<button class="btn">{{ $person->exists ? 'Yadda saxla' : 'Hesabı yarat' }}</button></form>
@if ($person->exists)<hr><h2>Parol</h2><p>Əməkdaş parolu unudubsa, ona yeni müvəqqəti parol verin.</p>
@include('partials.danger', ['bag' => 'parol', 'action' => route('users.reset', $person), 'text' => 'Yeni parol yarat', 'question' => 'Köhnə parol dərhal işləməyəcək. Yeni parolu əməkdaşa özünüz deməlisiniz.', 'yes' => 'Bəli, yeni parol yarat', 'noReason' => true])@endif</div>
@endsection
