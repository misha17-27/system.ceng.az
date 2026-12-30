@extends('layout')
@section('title', 'Başqa binaya ver')
@section('content')
@php([$isNear, $any] = [$site->id === $item->site_id, $targets->isNotEmpty() || $query !== ''])
<p class="crumb"><a href="{{ $url }}">Başqa bina seç</a></p>
<h1>{{ $site->name }}: hansı mövqe?</h1>
<p>@if ($same > 1)Bu adda bir neçə mövqe var. Material hansına verilir?@elseif ($same)Material hansı mövqeyə verilir?@else {{ $isNear ? 'Burada' : 'Orada' }} “{{ $item->name }}” adlı {{ $isNear ? 'başqa ' : '' }}mövqe yoxdur. @if ($any) Eyni materialdırsa, aşağıdan seçin. @endif @endif</p>
@if ($any)<form class="filter one" method="get" role="search"><input type="hidden" name="hara" value="{{ $site->code }}"><input type="hidden" name="siyahi" value="1"><input name="q" value="{{ $query }}" placeholder="Ad, kod və ya marka" aria-label="Axtarış"><button class="btn quiet">Axtar</button></form>@endif
@foreach ($targets as $position)<a class="row" href="{{ $url }}?{{ http_build_query(['hara' => $site->code, 'movqe' => $position->ref()]) }}"><strong><span class="code">{{ $position->code() }}</span> {{ $position->name }}</strong><span class="hint">{{ $position->hint() }}</span><b>{{ $position->unit }}</b></a>@endforeach
@if (! $any)<p class="empty">@if ($isNear) Burada {{ $item->unit }} ilə ölçülən başqa material yoxdur. <a href="{{ $url }}">Başqa bina seçin</a>. @else Orada {{ $item->unit }} ilə ölçülən material yoxdur. @endif</p>
@elseif ($targets->isEmpty())<p class="empty">Uyğun mövqe tapılmadı. Başqa söz yazın.</p>
@elseif ($total > $targets->count())<p class="hint">{{ $total }} mövqedən ilk {{ $targets->count() }}-si göstərilir. Tapmaq üçün adını yazın.</p>@endif
{{-- In its own building the same material would only get a second code. --}}
@unless ($isNear)<section>@if ($any)<h2>Siyahıda yoxdur?</h2>@endif<p>Material orada smetada olmayan yeni material kimi yazılır. Smeta mühəndisi onu yoxlayacaq.</p><a class="btn {{ $any ? 'quiet' : '' }}" href="{{ $url }}?{{ http_build_query(['hara' => $site->code, 'elave' => 1]) }}">Smetada yoxdur, yeni material kimi yaz</a></section>@endunless
@endsection
