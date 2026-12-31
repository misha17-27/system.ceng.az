@extends('layout')
@section('title', 'Cizgi ilə yoxlama')
@section('content')
<p class="crumb"><a href="{{ $project->url() }}">{{ $project->title() }}</a></p>
@php($isBegun = $check->drawings->isNotEmpty() || $check->gaps->isNotEmpty())
<div class="head"><h1>Cizgi ilə yoxlama</h1>@if ($isBegun || $hasExtras)<div class="actions">@if ($isBegun)<a class="btn quiet" href="{{ route('drawings', $project->id) }}">Cizgilər</a>@endif @if ($hasExtras)<a class="btn quiet" href="{{ route('extras', $project->id) }}">Smetadan kənar materiallar</a>@endif</div>@endif</div>
@if ($check->drawings->isEmpty() && $check->gaps->isEmpty())
<p class="empty">Hələ cizgi yoxdur.{{ $edits ? ' Cizgiləri və spesifikasiyaları yükləyin, sonra oradakı həcmləri yazın. Sistem onları smeta ilə müqayisə edəcək və fərqləri göstərəcək.' : '' }}</p>
@if ($edits)<div class="actions"><a class="btn" href="{{ route('drawings', $project->id) }}">Cizgi yüklə</a></div>@endif
@else
@unless ($planned)<p class="note warning">Bu layihədə hələ smeta yoxdur, müqayisə etməyə heç nə yoxdur. <a href="{{ $project->url() }}">Əvvəlcə smetanı yükləyin</a>.</p>@endunless
@if ($check->drawings->isEmpty())<p>Hələ cizgi yoxdur. Aşağıda əraziyə baxışda aşkar edilən işlər var.</p>@endif
@include('check.tiles')
@if ($unread->isNotEmpty())<p class="note warning">Hələ tam yoxlanılmayan sənədlər: @foreach ($unread->take(5) as $drawing)<a href="{{ route('drawings.show', $drawing->id) }}">{{ $drawing->title() }}</a>{{ $loop->last ? '' : ', ' }}@endforeach{{ $unread->count() > 5 ? ' və daha '.($unread->count() - 5) : '' }}.</p>@endif
<section id="aciq"><h2>Açıq suallar{{ $counts['open'] ? ": {$counts['open']}" : '' }}</h2>
@if ($counts['open'])@include('check.rows', ['list' => $lists['aciq']])
@else<p class="empty">{{ $counts['decided'] ? 'Bütün fərqlər üzrə qərar yazılıb.' : ($counts['equal'] ? 'Yazılan həcmlər smetaya uyğundur.' : 'Hələ müqayisə etməyə həcm yoxdur. Cizgini açın və oradakı həcmləri yazın.') }}</p>@endif</section>
@if ($counts['decided'])<section id="qerar"><h2>Qərar verilənlər: {{ $counts['decided'] }}</h2>
@include('check.rows', ['list' => $lists['qerar']])</section>@endif
@endif
@endsection
