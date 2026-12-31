@extends('layout')
@section('title', $title)
@section('content')
<p class="crumb"><a href="{{ $back }}">{{ $backText }}</a></p>
<div class="head"><h1>{{ $title }}</h1>@isset($button)<a class="btn quiet" href="{{ $button[1] }}">{{ $button[0] }}</a>@endisset</div><p>{{ $intro }}</p>
<form class="filter {{ isset($sites) ? '' : 'one' }}" method="get" role="search">@foreach ($kept ?? [] as $name => $value)<input type="hidden" name="{{ $name }}" value="{{ $value }}">@endforeach<input name="q" value="{{ $query }}" placeholder="Ad, kod və ya marka" aria-label="Axtarış">@isset($sites)<select name="bina" aria-label="Bina"><option value="">Bütün binalar</option>@foreach ($sites as $site)<option value="{{ $site->code }}" @selected($site->code === $chosen)>{{ $site->code }} {{ $site->name }}</option>@endforeach</select>@endisset<button class="btn">Axtar</button></form>
@foreach ($items as $item)
<a class="row" href="{{ $to($item) }}"><strong><span class="code">{{ $item->code() }}</span> {{ $item->name }}</strong><span class="hint">{{ $item->hint() }}@foreach ($notes[$item->ref()] ?? [] as $note)<br>{{ $note }}@endforeach</span><b>{{ $beside[$item->ref()] }}</b></a>
@endforeach
@if ($items->isEmpty())<p class="empty">{{ $query === '' ? $empty : $unfound ?? 'Uyğun mövqe tapılmadı. Başqa söz yazın.' }}</p>
@elseif ($total > $items->count())<p class="hint">{{ $total }} mövqedən ilk {{ $items->count() }}-si göstərilir. Tapmaq üçün adını yazın.</p>@endif
@isset($absent)<section><h2>Siyahıda yoxdur?</h2><p>Cizgidə olan, smetada olmayan işi və ya materialı ayrıca yazın. Sistem onu fərq kimi göstərəcək.</p><a class="btn quiet" href="{{ $absent }}">Smetada yoxdur</a></section>@endisset
@endsection
