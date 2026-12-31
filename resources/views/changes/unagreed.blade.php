{{-- What is done or bought and stands in no contract. "unagreed" is all of it, "loose" the rows of this page, see App\Support\Change\Unagreed. --}}
@php([$sees, $pays, $reads] = [$user->seesSale(), $user->seesCosts(), $user->seesReports()])
<section id="razilasdirilmamis" style="margin-top:0"><h2>Razılaşdırılmamış iş</h2>
<p>Bunlar görülüb və ya alınıb, amma müqavilədə hələ yoxdur: dəyişiklik təsdiqlənməyib.@if ($asks) Nə etmək lazım olduğu hər sətirdə yazılıb.@endif</p>
<table class="grid folds"><thead><tr><th>İş və ya material</th><th class="n">Artıq</th><th class="n">Nə vaxtdan</th>@if ($sees)<th class="n">Satış qiyməti ilə</th>@endif @if ($pays)<th class="n">Maya dəyəri</th>@endif<th>Dəyişiklik</th></tr></thead><tbody>
@foreach ($loose as $row)<tr><td class="what"><strong>{{ Str::limit($row->title, 140) }}</strong>@if ($row->hint)<span class="hint">{{ $row->hint }}</span>@endif @if ($row->about)<span class="hint">{{ $row->about }}</span>@endif</td>
<td class="n" data-l="Artıq"><strong>{{ qty($row->quantity) }} {{ $row->unit }}</strong></td>
<td class="n" data-l="Nə vaxtdan">@if ($row->since)@php($day = date('d.m.Y', strtotime($row->since)))@if ($row->report && $reads)<a href="{{ route('reports.show', $row->report) }}">{{ $day }}</a>@else{{ $day }}@endif @else<span class="hint">yoxdur</span>@endif</td>
@if ($sees)<td class="n" data-l="Satış qiyməti ilə">@if ($row->sale !== null){{ azn($row->sale) }}@elseif (isset($row->line))<span class="unknown">məlum deyil</span>@else<span class="hint">yoxdur</span>@endif</td>@endif
@if ($pays)<td class="n" data-l="Maya dəyəri">@if ($row->cost !== null){{ azn($row->cost) }}@if ($row->isPartial ?? false) <span class="partial">natamam</span>@endif @elseif ($row->source || isset($row->gap))<span class="unknown">məlum deyil</span>@else<span class="hint">yoxdur</span>@endif</td>@endif
<td>@if ($row->next && ! $row->change)@if ($row->report && $reads)<a href="{{ route('reports.show', $row->report) }}">Hesabatı düzəldin</a>@else{{ 'Hesabatı düzəldin' }}@endif: artıq hissəni <span class="code">{{ $row->next->code() }}</span> mövqeyinə yazın.
@elseif (isset($row->gap) && $row->source === null && ! $row->change)@if ($user->checksDrawings())Əvvəlcə cizgi ilə fərq üzrə qərar verin. <a href="{{ route('gaps.show', [$project->id, $row->gap->ref]) }}">Fərqə baxın</a>@else{{ 'Əvvəlcə layihə rəhbəri və ya smeta mühəndisi cizgi ilə fərq üzrə qərar verməlidir.' }}@endif
@else @include('changes.from', ['source' => $row->source, 'change' => $row->change, 'mayAsk' => $asks, 'button' => 'Sorğu aç'])
@if ($row->change && isset($row->line) && $row->asked->isLessThan($row->quantity))<span class="hint">{{ $row->asked->isZero() ? 'Sorğuda bu mövqenin həcmi yazılmayıb' : 'Sorğuda +'.qty($row->asked)." {$row->unit} yazılıb" }}, artıq iş isə {{ qty($row->quantity) }} {{ $row->unit }}.@if ($user->countsChanges()) Sorğunu düzəldin.@endif</span>@endif @endif</td></tr>
@endforeach</tbody></table>
@if ($sees)<p class="hint">Görülən işin cəmi, satış qiyməti ilə: <strong>{{ azn($unagreed->sale()) }} AZN</strong>.@if ($unagreed->unpriced()) {{ $unagreed->unpriced() }} mövqenin satış qiyməti məlum deyil, o, cəmə daxil edilməyib.@endif</p>@endif
@include('partials.pages', ['list' => $loose, 'back' => 'Əvvəlkilər', 'next' => 'Növbətilər'])</section>
