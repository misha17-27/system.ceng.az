@extends('layout')
@section('title', $archive ? 'Tender arxivi' : 'Tenderlər')
@section('content')
@include('partials.tabs')
<div class="head"><h1>{{ $archive ? 'Tender arxivi' : 'Tenderlər' }}</h1>@if (auth()->user()->editsProjects() && ! $archive)<a class="btn" href="{{ route('tenders.create') }}">Yeni tender</a>@endif</div>
<p class="hint">{{ $archive ? 'Uduzulan, imtina edilən və müqaviləsi imzalanan tenderlər.' : 'Dövlət tenderləri və özəl sifarişlər. Müqavilə imzalananda tender layihəyə çevrilir.' }}</p>
<div>@forelse ($tenders as $tender)@php($project = $tender->project)<a class="row" href="{{ route('tenders.show', $project->id) }}"><strong><span class="code">{{ $project->code }}</span> {{ $project->name }}</strong>
<span class="hint">{{ collect([$project->customer->name, $tender->number ? "№ {$tender->number}" : null, $tender->responsible->full_name])->filter()->implode(', ') }}
@if ($tender->daysLeft() !== null)<br><span class="{{ $tender->daysLeft() < 0 ? 'loss' : '' }}">Son tarix: {{ $tender->due_on->format('d.m.Y') }}, {{ $tender->leftName() }}</span>
@elseif ($project->contract)<br>{{ $project->contract->title() }}, {{ $project->contract->dated_on->format('d.m.Y') }}
@elseif ($tender->decided_on)<br>{{ collect([$tender->decided_on->format('d.m.Y'), $tender->reason])->filter()->implode(', ') }}@endif</span>
@include('partials.status', ['status' => $tender->state(), 'names' => $tender::STATUSES])</a>
@empty<p class="empty">{{ $archive ? 'Arxivdə hələ tender yoxdur.' : 'Hələ tender yoxdur.'.(auth()->user()->editsProjects() ? ' Yeni sifariş gələndə “Yeni tender” düyməsini basın.' : ' Sizə tender təyin ediləndə burada görünəcək.') }}</p>@endforelse</div>
@include('partials.pages', ['list' => $tenders])
<p style="margin-top:24px"><a class="btn quiet" href="{{ route('tenders', $archive ? [] : ['hal' => 'arxiv']) }}">{{ $archive ? 'Davam edən tenderlər' : 'Arxiv' }}</a></p>
@endsection
