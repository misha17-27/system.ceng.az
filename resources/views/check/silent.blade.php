@extends('layout')
@section('title', 'Cizgidə yazılmayan mövqelər')
@section('content')
<p class="crumb"><a href="{{ route('check', $project->id) }}">Cizgi ilə yoxlama</a></p><h1>Cizgidə yazılmayan mövqelər</h1>
<p>Smetada var, amma heç bir sənəddə həcmi yazılmayıb. Bəlkə hələ oxunmayıb. Cizgidə doğrudan yoxdursa, həmin sənəddə bu mövqeni seçin və 0 yazın: fərq kimi görünəcək.</p>
@include('check.tiles')
@foreach ($lines as $line)<div class="row"><strong><span class="code">{{ $line->code() }}</span> {{ $line->name }}</strong><span class="hint">{{ $line->hint() }}</span><b>{{ qty($line->plan()) }} {{ $line->unit }}</b></div>@endforeach
@if ($lines->isEmpty())<p class="empty">Smetanın bütün mövqeləri üzrə cizgidən həcm yazılıb.</p>@endif
@include('partials.pages', ['list' => $lines, 'back' => 'Əvvəlki səhifə', 'next' => 'Növbəti səhifə'])
@endsection
