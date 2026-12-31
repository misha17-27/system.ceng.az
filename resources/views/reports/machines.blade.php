@extends('layout')
@section('title', 'Texnika')
@section('content')
@php([$arrive, $whose] = [route('deals.machine', [$report->project_id, 'hesabat' => $report->id]), App\Support\Labour\Machines::owners($rows->pluck('deal'))])
<div class="narrow"><p class="crumb"><a href="{{ route('reports.show', $report->id) }}">{{ $report->title() }}</a></p>
<h1>Texnika nə qədər işləyib?</h1><p>Yalnız {{ $report->work_date->format('d.m.Y') }} üçün.@if ($rows->isNotEmpty()) İşləməyibsə, boş saxlayın.@endif</p>
@if ($rows->isEmpty())<div class="empty"><h2>Həmin gün bu binada texnika yazılmayıb</h2>@if ($elsewhere)@include('reports.elsewhere')@else Gəlibsə, əvvəlcə onu yazın.@endif</div><a class="btn wide" style="margin-top:18px" href="{{ $arrive }}">Texnika gəldi</a>
@else
<form method="post" action="{{ route('reports.machines', $report->id) }}">@csrf
@foreach ($rows as $id => $row)@php($deal = $row->deal)<div class="also"><input type="hidden" name="units[{{ $id }}]" value="{{ $deal->unit }}">
@include('partials.input', ['name' => "rows.{$id}", 'label' => "{$deal->machine->title()}, {$deal->unit}", 'optional' => true, 'value' => box($row->quantity), 'extra' => ['inputmode' => $deal->unit === 'reys' ? 'numeric' : 'decimal', 'autocomplete' => 'off'],
    'hint' => implode(' ', array_filter([collect([$whose[$id], $deal->operator ? "operator: {$deal->operator}" : null, $deal->site?->code])->filter()->implode(', ').'.', $deal->unit === 'gün' ? 'Yarım gün üçün 0,5 yazın.' : null, $row->others ? 'Bu gün artıq yazılıb: '.App\Support\Report\MachineTime::said($row->others).'.' : null]))])
@if ($row->isLost)<p class="note">Köhnə hesabat üzrə haqqı ləğv edilib. İşləyibsə, vaxtını yenidən yazın.</p>@endif</div>@endforeach
<button class="btn wide">Yaz</button></form>
<p style="margin-top:18px"><a href="{{ $arrive }}">Siyahıda olmayan texnika gəlib</a></p>@endif</div>
@endsection
