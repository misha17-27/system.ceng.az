@extends('layout')
@section('title', $project->name)
@section('content')
@php($staff = ! auth()->user()->isOutsider())
@if ($staff)<p class="crumb"><a href="{{ route('projects.show', $project->id) }}">{{ $project->title() }}</a></p><p class="note">Sifarişçi bu səhifəni belə görür.</p>@elseif (! request()->routeIs('home', 'cabinet'))<p class="crumb"><a href="{{ route('home') }}">Layihələr</a></p>@endif
<div class="head"><div><span class="code">{{ $project->code }}</span> <span class="tag {{ $project->status }}">{{ $project::STATUSES[$project->status] }}</span><h1>{{ $project->name }}</h1>@if ($project->address)<p class="hint">{{ $project->address }}</p>@endif
{{-- Only the name: phones and addresses of the staff stay inside. --}}
@if ($contact)<p>Əlaqələndirici şəxs: <strong>{{ $contact->full_name }}</strong></p>@endif @if ($project->handed_on)<p>Təhvil verilib: {{ $project->handed_on->format('d.m.Y') }}</p>@endif</div>
@can('edit-projects')@php($chooses = auth()->user()->editsCabinet() && ! $project->isClosed())<a class="btn {{ $chooses ? '' : 'quiet' }}" href="{{ route('cabinet.files', $project->id) }}">{{ $chooses ? 'Foto və sənədləri seç' : 'Foto və sənədlərə bax' }}</a>@endcan</div>
{{-- The customer has agreed to the days of the contract. How the staff plans the work inside of them is its own affair. --}}
@php([$starts, $ends] = $project->contract ? [$project->contract->starts_on, $project->contract->endsOn()] : [$project->starts_on, $project->ends_on])
@if ($starts || $ends)<dl class="sums small">@if ($starts)<div><dt>Başlama tarixi</dt><dd>{{ $starts->format('d.m.Y') }}</dd></div>@endif @if ($ends)<div><dt>Bitmə tarixi</dt><dd>{{ $ends->format('d.m.Y') }}</dd></div>@endif</dl>@endif
{{-- What waits for the customer stands above, and what is over does not push it down. --}}
@includeWhen($changesFirst, 'cabinet.changes')
@if ($asked->isNotEmpty())<section id="tesdiq"><h2>{{ $answers ? 'Sizdən cavab gözlənilir' : 'Təsdiq gözləyən materiallar' }}</h2>
@foreach ($asked as $approval)@include('cabinet.question')@endforeach</section>@endif
@if ($hasApprovals)<p><a class="btn quiet" href="{{ route('cabinet.approvals', $project->id) }}">Materialların təsdiqi: bütün qərarlar</a></p>@endif
@includeWhen(! $changesFirst && $changes->isNotEmpty(), 'cabinet.changes')
<section><h2>İcra faizi</h2><div class="progress">@if ($percent === null)<p>Faiz hələ hesablanmır.</p>@else<b>{{ qty($percent) }}%</b><progress max="100" value="{{ $percent }}" aria-label="İcra faizi"></progress>@include('changes.since', ['mayOpen' => false, 'what' => 'Müqavilə'])@endif</div></section>
@if ($open = array_filter(App\Support\Control\Cabinet::SECTIONS, $project->opens(...), ARRAY_FILTER_USE_KEY))<section>@foreach ($open as $section => $name)<a class="row" href="{{ route(App\Support\Control\Cabinet::PAGES[$section], $project->id) }}"><strong>{{ $name }}</strong></a>@endforeach</section>@endif
<section id="senedler"><h2>Sənədlər</h2>
@if ($documents->isEmpty())<p class="empty">Hələ sənəd yoxdur.</p>@else @include('partials.files', ['files' => $documents])@endif</section>
<section id="fotolar"><h2>Fotolar</h2>
@if ($photos->isEmpty())<p class="empty">Hələ foto yoxdur.</p>@else<ul class="album">@foreach ($photos as $photo)@php($caption = $photo->attachable->work_date->format('d.m.Y').', '.$photo->attachable->site->name)<li><a href="{{ route('files.show', $photo->id) }}" target="_blank" rel="noopener"><img src="{{ route('files.tile', $photo->id) }}" alt="Foto: {{ $caption }}" loading="lazy"></a><p class="hint">{{ $caption }}</p></li>@endforeach</ul>
@include('partials.pages', ['list' => $photos])@endif</section>
@endsection
