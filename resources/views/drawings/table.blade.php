@extends('layout')
@section('title', 'Həcmlər Excel cədvəlində')
@section('content')
<p class="crumb"><a href="{{ route('drawings.show', $drawing->id) }}">{{ $drawing->title() }}</a></p><h1>Həcmlər Excel cədvəlində</h1>
@if ($problems)<p class="note error" role="alert"><strong>{{ $wrong }} səhv tapıldı.</strong> Heç nə saxlanılmadı. Səhvləri Excel faylında düzəldin və faylı yenidən yükləyin.</p>
<table class="grid" style="margin-bottom:28px"><thead><tr><th>Sətir</th><th>Ad</th><th>Səhv</th></tr></thead><tbody>@foreach ($problems as $problem)<tr><td class="code" data-l="Sətir">{{ $problem['row'] }}</td><td class="what"><strong>{{ $problem['name'] ?: 'Adsız' }}</strong></td><td class="wrong">{{ $problem['text'] }}</td></tr>@endforeach</tbody></table>
@if ($wrong > count($problems))<p class="hint">İlk {{ count($problems) }} səhv göstərilir.</p>@endif @endif
<ol><li>Cədvəli götürün. Smetanın bütün mövqeləri orada artıq yazılıb.</li>
<li>“Cizgidə” sütununa bu sənəddəki həcmi yazın. Sənəddə olmayan mövqeni boş saxlayın, oxunmayan həcm üçün ? yazın.</li>
<li>Smetada olmayan materialı aşağıda yeni sətirdə yazın: “Kod” boş qalsın, bina kodunu, adı, vahidi və həcmi doldurun.</li>
<li>Faylı saxlayın və bura yükləyin. Sonra düzəliş lazım olsa, cədvəli yenidən götürün.</li></ol>
<p><a class="btn quiet" href="{{ route('drawings.table.excel', $drawing->id) }}">Cədvəli götür</a></p>
<form class="narrow left" style="margin-top:28px" method="post" enctype="multipart/form-data">@csrf<input type="hidden" name="version" value="{{ $version }}">
@include('partials.input', ['name' => 'file', 'label' => 'Doldurulmuş cədvəl (.xlsx)', 'type' => 'file', 'extra' => ['accept' => '.xlsx']])
@if ($count)<label class="check"><input type="checkbox" name="only" value="1" @checked(old('only'))> <span>Cədvəldə olmayan həcmlər bu sənəddən silinsin</span></label><p class="hint">Bu sənəddə indi {{ $count }} həcm var. Qutunu işarələməsəniz, cədvəldə olmayanlar qalacaq.</p>@endif
<button class="btn">Cədvəli yüklə</button></form>
@endsection
