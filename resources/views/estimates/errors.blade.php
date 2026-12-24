<p class="note error" role="alert"><strong>{{ count($problems) }} səhv tapıldı.</strong> Smeta saxlanılmadı. Səhvləri Excel faylında düzəldin və faylı yenidən yükləyin.</p>
<table class="grid"><thead><tr><th>Sətir</th><th>Ad</th><th>Səhv</th></tr></thead><tbody>
@foreach (array_slice($problems, 0, 200) as $problem)<tr><td class="code" data-l="Sətir">{{ $problem['row'] }}</td><td class="what"><strong>{{ $problem['name'] ?: 'Adsız' }}</strong></td><td class="wrong">{{ $problem['text'] }}</td></tr>@endforeach</tbody></table>
@if (count($problems) > 200)<p class="hint">İlk 200 səhv göstərilir.</p>@endif
<p><a class="btn" href="{{ $again }}">Düzəldilmiş faylı yüklə</a></p>
