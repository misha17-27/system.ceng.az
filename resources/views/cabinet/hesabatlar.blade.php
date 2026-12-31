@extends('layout')
@section('title', $title)
@section('content')
@include('cabinet.part')
@forelse ($reports as $report)<section><h2>{{ $report->work_date->format('d.m.Y') }}, {{ $report->site->name }}</h2><p class="hint">Hava: {{ $report::WEATHER[$report->weather] }}</p>
@if ($report->customer_note)<p class="note lines">{{ $report->customer_note }}</p>@endif
@foreach ($report->works as $work)@continue(! $volumes[$work->id]->isPositive())<div class="row"><strong>{{ $work->line->name }}</strong><b>{{ qty($volumes[$work->id]) }} {{ $work->line->unit }}</b></div>@endforeach
@if ($report->attachments->isNotEmpty())<ul class="album">@foreach ($report->attachments as $photo)<li><a href="{{ route('files.show', $photo->id) }}" target="_blank" rel="noopener"><img src="{{ route('files.tile', $photo->id) }}" alt="Foto {{ $loop->iteration }}: {{ $report->work_date->format('d.m.Y') }}" loading="lazy"></a></li>@endforeach</ul>@endif</section>
@empty<p class="empty">Hələ açılmış hesabat yoxdur.</p>@endforelse
@include('partials.pages', ['list' => $reports])
@endsection
