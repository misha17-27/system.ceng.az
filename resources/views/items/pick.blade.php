@extends('layout')
@section('title', $title)
@section('content')
<p class="crumb"><a href="{{ $back }}">{{ $backText }}</a></p>
<h1>{{ $forParent ? 'Əsas materialı seçin' : $title }}</h1>
<p>{{ $forParent ? 'Yeni detal smetadakı hansı materiala aiddir?' : 'Materialı tapın və üzərinə basın.' }}</p>
<form class="filter" method="get" role="search">
  @if ($forParent)<input type="hidden" name="elave" value="1"><input type="hidden" name="esas" value="sec">@endif
  @foreach ($keep as $kept => $said)<input type="hidden" name="{{ $kept }}" value="{{ $said }}">@endforeach

  <input name="q" value="{{ $query }}" placeholder="Ad, kod və ya marka" aria-label="Axtarış">
  <select name="bina" aria-label="Bina"><option value="">Bütün binalar</option>@foreach ($sites as $site)<option value="{{ $site->code }}" @selected($site->code === $chosen)>{{ $site->code }} {{ $site->name }}</option>@endforeach</select>
  <button class="btn">Axtar</button>
</form>
@foreach ($items as $item)
<a class="row" href="{{ $url }}?{{ http_build_query([...$keep, ...$forParent ? ['elave' => 1, 'esas' => $item->ref()] : ['movqe' => $item->ref()]]) }}"><strong><span class="code">{{ $item->code() }}</span> {{ $item->name }}</strong><span class="hint">{{ $item->hint() }}</span><b>{{ $item->unit }}</b></a>
@endforeach
@if ($items->isEmpty())<p class="empty">{{ $query === '' && $chosen === '' ? 'Bu layihənin smetasında hələ material yoxdur.' : 'Uyğun material tapılmadı. Başqa söz yazın.' }}</p>
@elseif ($total > $items->count())<p class="hint">{{ $total }} materialdan ilk {{ $items->count() }}-si göstərilir. Tapmaq üçün adını yazın.</p>@endif
@unless ($forParent || ($fixed ?? false))<section><h2>Material siyahıda yoxdur?</h2><p>Smetada olmayan materialı ayrıca yazın. Smeta mühəndisi onu yoxlayacaq.</p><a class="btn quiet" href="{{ $url }}?{{ http_build_query(['elave' => 1, ...$query === '' ? [] : ['ad' => $query]]) }}">Smetada yoxdur, yeni material</a></section>@endunless
@endsection
