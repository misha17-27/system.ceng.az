@extends('layout')
@section('title', $row->person->full_name)
@section('content')
@php($day = fn (string $date) => Illuminate\Support\Carbon::parse($date)->format('d.m.Y'))
<p class="crumb"><a href="{{ route('control', $period) }}#emekdaslar">Nəzarət</a></p>
<h1>{{ $row->person->full_name }}</h1><p class="hint">{{ collect([$row->person->roleNames(), $row->person->phone])->filter()->implode(', ') }}<br>{{ $day($period['bas']) }} – {{ $day($period['son']) }}</p>
@if ($row->expected)<section><h2>Hesabat verib: {{ $row->expected - count($row->missing) }} / {{ $row->expected }}</h2>
@forelse ($row->missing as $date)<div class="row"><strong>{{ $day($date) }}</strong><span class="tag loss">Hesabat yoxdur</span></div>@empty<p class="empty">Bütün iş günləri üçün hesabat verib.</p>@endforelse</section>@endif
<section><h2>Vaxtında görülən tapşırıq: {{ $row->inTime->count() }}</h2>@include('tasks.rows', ['tasks' => $row->inTime, 'empty' => 'Bu dövrdə yoxdur.'])</section>
<section><h2>Gecikən tapşırıq: {{ $row->late->count() }}</h2>@include('tasks.rows', ['tasks' => $row->late, 'empty' => 'Bu dövrdə yoxdur.'])</section>
<section><h2>Geri qaytarılan hesabat: {{ $row->returned->count() }}</h2>
@forelse ($row->returned as $report)<a class="row" href="{{ route('reports.show', $report->id) }}"><strong>{{ $report->title() }}</strong><span class="hint">{{ $report->project->title() }}. Səbəb: {{ $report->return_reason }}</span>@include('partials.status', ['status' => $report->status, 'names' => $report::STATUSES])</a>
@empty<p class="empty">Bu dövrdə yoxdur.</p>@endforelse</section>
@endsection
