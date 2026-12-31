@extends('layout')
@section('title', 'Gündəlik hesabatlar')
@section('content')
<p class="crumb"><a href="{{ route('projects.show', $project->id) }}">{{ $project->title() }}</a></p>
<div class="head"><h1>Gündəlik hesabatlar</h1>@if (auth()->user()->writesReports() && ! $project->isClosed())<a class="btn" href="{{ route('reports.create', $project->id) }}">Hesabat yaz</a>@endif</div>
@forelse ($reports as $report)<a class="row" href="{{ route('reports.show', $report->id) }}"><strong>{{ $report->work_date->format('d.m.Y') }}, <span class="code">{{ $report->site->code }}</span> {{ $report->site->name }}</strong><span class="hint">{{ $report->user->full_name }}, {{ match (true) { $report->works_count > 0 => "{$report->works_count} iş", $report->has_machines && blank($report->idle_reason) => 'texnika işləyib', default => 'iş dayanıb' } }}@if ($report->corrects_id), düzəliş @endif</span><span>@if ($report->isReplaced())<span class="tag">Düzəldilib</span>@else @include('partials.status', ['status' => $report->status, 'names' => $report::STATUSES])@endif</span></a>
@empty<p class="empty">@if ($project->isClosed())Bu layihədə hesabat olmayıb.@else Hələ hesabat yoxdur. @can('write-reports')Hər iş gününün sonunda nə görüldüyünü yazın: işlər, material, fotolar.@else Sahədən hesabat gələndə burada görünəcək.@endcan @endif</p>@endforelse
@include('partials.pages', ['list' => $reports])
@endsection
