@extends('layout')
@section('title', 'Qrafik Excel cədvəlində')
@section('content')
<p class="crumb"><a href="{{ route('schedule', $project->id) }}">İş qrafiki</a></p><h1>Qrafik Excel cədvəlində</h1>
@if ($problems)<p class="note error" role="alert"><strong>{{ $wrong }} səhv tapıldı.</strong> Heç nə saxlanılmadı. Səhvləri Excel faylında düzəldin və faylı yenidən yükləyin.</p>
<table class="grid" style="margin-bottom:28px"><thead><tr><th>Sətir</th><th>İş</th><th>Səhv</th></tr></thead><tbody>@foreach ($problems as $problem)<tr><td class="code" data-l="Sətir">{{ $problem['row'] }}</td><td class="what"><strong>{{ $problem['name'] ?: 'Adsız' }}</strong></td><td class="wrong">{{ $problem['text'] }}</td></tr>@endforeach</tbody></table>
@if ($wrong > count($problems))<p class="hint">İlk {{ count($problems) }} səhv göstərilir.</p>@endif @endif
<ol><li>Cədvəli götürün. Smetanın bütün mövqeləri və qrafikdəki işlər orada artıq yazılıb.</li>
<li>Hər işə “Başlama” və “Bitmə” tarixini, “Məsul şəxs”i yazın. Hələ planlaşdırmadığınız mövqeni boş saxlayın.@if ($hasBegun) İş artıq başlayıbsa, həcmi olduğu kimi saxlayın: sistem hesabatlarda görülən hissəni özü nəzərə alacaq.@endif</li>
<li>Bir mövqeni bölmək üçün onun sətrini köçürün, yeni sətrə başqa nömrə və ad yazın, həcmi sətirlər arasında bölün.</li>
<li>İş başqa iş bitəndən sonra başlayırsa, həmin işin nömrəsini “Əvvəlki işlər (№)” sütununa yazın. Bir neçə nömrəni nöqtəli vergüllə ayırın: 3; 5.</li>
<li>Faylı saxlayın və bura yükləyin. Yeni tarixlər qrafiki təsdiqləyəndən sonra qüvvəyə minəcək.</li></ol>
<p><a class="btn quiet" href="{{ route('schedule.excel', $project->id) }}">Cədvəli götür</a></p>
<form class="narrow left" style="margin-top:28px" method="post" action="{{ route('schedule.load', $project->id) }}" enctype="multipart/form-data">@csrf
@include('partials.input', ['name' => 'file', 'label' => 'Doldurulmuş cədvəl (.xlsx)', 'type' => 'file', 'extra' => ['accept' => '.xlsx']])
<p class="hint">Cədvəldən sildiyiniz iş qrafikdən silinmir. Onu işin öz səhifəsində çıxarın.</p>
<button class="btn">Cədvəli yüklə</button></form>
@endsection
