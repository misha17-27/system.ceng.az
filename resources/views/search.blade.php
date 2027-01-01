@extends('layout')
@section('title', 'Axtarış')
@section('content')
@php($most = $only ? App\Support\Search\Search::SHOWN : $search->shown())
<h1>Axtarış</h1>
@foreach ($search->notes as $note)<p class="note warning" role="status">{{ $note }}</p>@endforeach
@if ($search->isNamed)<p class="hint">{{ $search->notes ? 'Bunlara baxın:' : 'Bir neçə uyğunluq tapıldı. Lazım olanı seçin.' }}</p>
@elseif ($search->groups)<p class="hint">“{{ $query }}” üzrə tapılanlar</p>
@elseif ($query !== '')<p class="note warning" role="status">“{{ $query }}” üzrə heç nə tapılmadı. {{ $search->isClosed ? 'Bu bölmə sizə açıq deyil.' : ($search->isEmpty ? 'Bu bölmədə hələ heç nə yoxdur.' : 'Sözü qısaldın və ya başqa cür yazın.') }}</p>@endif
@foreach ($only ? [$only => $search->groups[$only]] : $search->groups as $kind => $rows)<section><h2>{{ App\Support\Search\Search::heading($kind) }}</h2>
@foreach ($rows->take($most) as $row)
@if (isset($row['stock']))<div class="row"><strong><a href="{{ $row['url'] }}">{{ $row['title'] }}</a></strong><span class="hint">{{ $row['hint'] }}, {{ $row['value'] }}</span><a class="btn quiet" href="{{ $row['stock'] }}">Qalıq</a></div>
@else<a class="row" href="{{ $row['url'] }}"><strong>{{ $row['title'] }}</strong><span class="hint">{{ $row['hint'] }}@isset($row['kept'])<br>{{ Illuminate\Support\Str::ucfirst($row['kept']) }}@endisset</span><b>{{ $row['value'] }}</b></a>@endif
@endforeach
@if ($rows->count() > App\Support\Search\Search::SHOWN && $most === App\Support\Search\Search::SHOWN)<p class="hint">Hamısı göstərilmir. Dəqiq tapmaq üçün bir söz də əlavə edin.</p>
@elseif ($rows->count() > $most)<p><a class="btn quiet" href="{{ route('search', ['q' => $query, 'bolme' => $kind]) }}">Hamısını göstər</a></p>@endif</section>
@endforeach
@if ($only)<p><a class="btn quiet" href="{{ route('search', ['q' => $query]) }}">Bütün tapılanlar</a></p>@endif
@if (! $search->groups)<div class="empty"><h2>Necə axtarmaq olar</h2>
<p>Yuxarıdakı sahəyə ad, marka, kod, nömrə və ya gün yazın, yaxud mikrofonu basıb deyin. Adi sözlərlə soruşmaq da olar: “Anbarda nə qədər sement qalıb?”. Böyük və kiçik hərflər, ə, ö, ü, ş, ç, ğ, ı fərq etmir.</p>
<p>Səhifəni birbaşa açmaq üçün:</p>
<ul>@canany(['see-cash', 'see-wages'])<li><strong>borc</strong> və {{ collect([...(Gate::allows('see-cash') ? ['təchizatçının'] : []), ...(Gate::allows('see-wages') ? ['ustanın'] : []), ...(Gate::allows('see-cash') ? ['layihənin'] : [])])->join(', ', ' və ya ') }} adı: borcu göstərir</li>@endcanany
<li><strong>qalıq</strong> və materialın adı: anbarda qalığı göstərir</li>
<li><strong>smeta</strong> və layihənin adı: smetanı açır</li>
@can('see-schedule')<li><strong>qrafik</strong> və layihənin adı: iş qrafikini açır</li>@endcan
@can('see-reports')<li><strong>dünənki hesabat</strong>: həmin günün hesabatını açır</li>@endcan
@can('see-changes')<li><strong>dəyişiklik</strong> və layihənin adı: müqavilənin necə dəyişdiyini və nəyin gözlədiyini göstərir</li>@endcan
@can('see-purchases')<li><strong>təchizatçı</strong> və adı: təchizatçının səhifəsini açır</li>@endcan
<li>bölmənin adı, məsələn <strong>{{ Gate::allows('see-cash') ? 'kassa' : 'tapşırıqlar' }}</strong>: bölməni açır</li></ul>
@can('use-assistant')<p>Hesablamaq və müqayisə etmək lazımdırsa, sualı Claude proqramında verin: <a href="{{ route('assistant') }}">Səsli köməkçi</a></p>@endcan</div>@endif
@endsection
