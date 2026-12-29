<p>Bitməmiş işlərə lazım olan materiallar. Birinci almaq lazım olan yuxarıdadır. Son alış günü belə hesablanır: sahədə lazım olduğu gündən çatdırılma, qəbul, sifarişçinin təsdiqi və ehtiyat günləri çıxılır.</p>
@include('schedule.building')
@if ($needs->isEmpty())<p class="empty">{{ $schedule->works->isEmpty() ? 'Materiallar qrafik təsdiqlənəndən sonra hesablanacaq.' : ($site ? 'Bu binanın bitməmiş işlərinə' : 'Bitməmiş işlərə').' material yazılmayıb. İşi açın və lazım olan materialı əlavə edin.' }}</p>
@else
<table class="grid"><thead><tr><th>Material</th><th>İş</th><th class="n">Lazımdır</th><th class="n">Yerindədir</th><th class="n">Yoldadır</th><th class="n">Alınmalıdır</th><th>Son alış günü</th></tr></thead><tbody>
@foreach ($needs as $need)@php([$item, $task] = [$need->item(), $need->work->task])<tr><td class="what"><strong><span class="code">{{ $item->code() }}</span> {{ $item->name }}</strong></td>
<td class="what"><a href="{{ route('schedule.show', $task->id) }}">{{ $task->titleBeside($item->site_id) }}</a><span class="hint">{{ $need->neededOn()->format('d.m.Y') }} tarixinə</span></td>
@include('schedule.need')
<td data-l="Son alış günü">{{ $need->buyBy()->format('d.m.Y') }}@if ($need->lacksTerm())<br><span class="unknown">çatdırılma müddəti yazılmayıb</span>@endif<br><span class="tag {{ $need->tone() }}">{{ $need::STATES[$need->state()] }}</span>@includeWhen($need->approval !== 'free' && $need->missing->isPositive(), 'schedule.approval')
@if ($asks && $need->toAsk()->isPositive())<br><a href="{{ $need->askUrl($project) }}">Sifariş et</a>@elseif ($need->asked->isPositive())<br><span class="hint">sifariş yazılıb, hələ təchizatçıya verilməyib</span>@endif</td></tr>@endforeach</tbody></table>
@include('partials.pages', ['list' => $needs, 'back' => 'Əvvəlkilər', 'next' => 'Növbətilər'])
@endif
