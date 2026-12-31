@extends('layout')
@section('title', 'Axtarış')
@section('content')
<h1>Axtarış</h1>
@if ($choose)<p class="hint">Bir neçə uyğunluq tapıldı. Lazım olanı seçin.</p>
@elseif ($groups)<p class="hint">“{{ $query }}” üzrə tapılanlar</p>
@elseif ($query !== '')<p class="note warning" role="status">“{{ $query }}” üzrə heç nə tapılmadı. Sözü qısaldın və ya başqa cür yazın.</p>@endif
@foreach ($groups as $heading => $rows)<section><h2>{{ $heading }}</h2>
@foreach ($rows->take(App\Support\Search::SHOWN) as $row)
@if (isset($row['stock']))<div class="row"><strong><a href="{{ $row['url'] }}">{{ $row['title'] }}</a></strong><span class="hint">{{ $row['hint'] }}, {{ $row['value'] }}</span><a class="btn quiet" href="{{ $row['stock'] }}">Qalıq</a></div>
@else<a class="row" href="{{ $row['url'] }}"><strong>{{ $row['title'] }}</strong><span class="hint">{{ $row['hint'] }}@isset($row['kept'])<br>{{ Illuminate\Support\Str::ucfirst($row['kept']) }}@endisset</span><b>{{ $row['value'] }}</b></a>@endif
@endforeach
@if ($rows->count() > App\Support\Search::SHOWN)<p class="hint">Hamısı göstərilmir. Dəqiq tapmaq üçün bir söz də əlavə edin.</p>@endif</section>
@endforeach
@if (! $groups)<div class="empty"><h2>Necə axtarmaq olar</h2>
<p>Yuxarıdakı sahəyə ad, marka, kod və ya nömrə yazın. Böyük və kiçik hərflər, ə, ö, ü, ş, ç, ğ, ı fərq etmir.</p>
<p>Səhifəni birbaşa açmaq üçün:</p>
<ul>@canany(['see-cash', 'see-wages'])<li><strong>borc</strong> və {{ collect([...(Gate::allows('see-cash') ? ['təchizatçının'] : []), ...(Gate::allows('see-wages') ? ['ustanın'] : []), ...(Gate::allows('see-cash') ? ['layihənin'] : [])])->join(', ', ' və ya ') }} adı: borcu göstərir</li>@endcanany
<li><strong>qalıq</strong> və materialın adı: anbarda qalığı göstərir</li>
<li><strong>smeta</strong> və layihənin adı: smetanı açır</li>
@can('see-changes')<li><strong>dəyişiklik</strong> və layihənin adı: müqavilənin necə dəyişdiyini və nəyin gözlədiyini göstərir</li>@endcan
@can('see-purchases')<li><strong>təchizatçı</strong> və adı: təchizatçının səhifəsini açır</li>@endcan</ul>
@can('use-assistant')<p>Axtarış bütöv sualları başa düşmür. Onları Claude proqramında verin: <a href="{{ route('assistant') }}">Səsli köməkçi</a></p>@endcan</div>@endif
@endsection
