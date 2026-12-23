{{-- Looking for a line in a long list. With boxes to type in on the page it belongs to their form ("saves"), so that what has been typed is kept first. --}}
@php($box = $saves ? 'yeni_' : '')
@php($shown = fn (string $key) => $saves && old('yeni_q') !== null ? old("yeni_{$key}") : ($filter[$key] ?? ''))
@if ($saves)<div class="filter" role="search">@else<form class="filter" method="get" role="search">@endif

  <input name="{{ $box }}q" value="{{ $shown('q') }}" placeholder="Ad, kod və ya marka" aria-label="Mövqe axtar">
  <select name="{{ $box }}bina" aria-label="Bina"><option value="">Bütün binalar</option>@foreach ($sites->sortBy('code') as $site)<option value="{{ $site->code }}" @selected($site->code === $shown('bina'))>{{ $site->code }} {{ $site->name }}</option>@endforeach</select>
  <button class="btn quiet" @if ($saves) name="action" value="find" @endif>Göstər</button>
  @if ($filter) @if ($saves)<button class="btn quiet" name="action" value="clear">Təmizlə</button>@else<a class="btn quiet" href="{{ url()->current() }}">Təmizlə</a>@endif @endif
  @if ($only)<label class="check"><input type="checkbox" name="{{ $box }}natamam" value="1" @checked($shown('natamam'))> <span>{{ $only }}</span></label>@endif
@if ($saves)</div>@else</form>@endif

