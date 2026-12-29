@extends('layout')
@php($new = ! $template->exists)
@section('title', $new ? 'Yeni siyahı' : $template->name)
@section('content')
<div class="narrow"><p class="crumb"><a href="{{ route('preparations.templates') }}">Hazırlıq işlərinin siyahıları</a></p><h1>{{ $new ? 'Yeni siyahı' : $template->name }}</h1>
<p>Hər sətirdə bir iş yazın. Dəyişiklik artıq götürülmüş layihələrə toxunmur.</p>
<form method="post">@csrf @unless ($new)@method('put')@include('partials.mark')@endunless
@include('partials.input', ['name' => 'name', 'label' => 'Siyahının adı', 'value' => $template->name, 'extra' => ['maxlength' => 100, 'placeholder' => 'Məsələn: şəhərdə ofis binası']])
@foreach (App\Models\Preparation::AREAS as $area => $name)@include('partials.input', ['name' => "rows.{$area}", 'label' => $name, 'textRows' => 5, 'optional' => true, 'value' => implode("\n", $template->works[$area] ?? [])])
@endforeach
<button class="btn wide">Yadda saxla</button></form>
@unless ($new)<hr>@include('partials.danger', ['bag' => 'sil', 'action' => route('preparations.templates.edit', $template->id), 'text' => 'Siyahını sil', 'question' => 'Siyahı silinəcək. Layihələrə götürülmüş işlər qalacaq.', 'yes' => 'Bəli, sil', 'deletes' => true, 'mark' => $errors->any() && ! $errors->has('project') ? old('version', $version) : $version])@endunless</div>
@endsection
