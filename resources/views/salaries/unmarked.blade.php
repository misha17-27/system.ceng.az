{{-- Working days of which nobody has said who was there. Each of them leads to its own page. --}}
@php($day = fn (string $date) => Carbon\Carbon::parse($date))
<section id="qeydsiz"><h2>Qeyd olunmayan günlər</h2>
<p>Qeyd olunmayan gün “gəlməyib” demək deyil. @can('mark-workers')Günə basın və kimin gəldiyini qeyd edin.@else Bu günləri iş icraçısı və ya layihə rəhbəri qeyd edir.@endcan @if ($list->losesDays)Günlük işləyənə qeyd olunmayan gün üçün haqq hesablanmır: işləyibsə, həmin gün mütləq qeyd olunmalıdır.@endif</p>
@if ($tied = $list->tied())<p class="note warning">{{ App\Support\Text::some($tied, 5) }}: başqa layihədə də maaşı var, ona görə bu günlərdə harada işlədiyi mütləq qeyd olunmalıdır.</p>@endif
@foreach (array_chunk($list->unmarked, 6, true) as $some)@if ($loop->index === 1)<details class="more"><summary class="btn quiet">Daha {{ count($list->unmarked) - 6 }} gün</summary>@endif
@foreach ($some as $date => $names)<a class="row" href="{{ route('attendance', [$project->id, 'gun' => $date]) }}"><strong>{{ $day($date)->format('d.m.Y') }}, {{ App\Support\Schedule\Workdays::DAYS[$day($date)->dayOfWeekIso] }}</strong><span class="hint">{{ implode(', ', array_slice($names, 0, 5)) }}{{ count($names) > 5 ? ' və daha '.(count($names) - 5).' nəfər' : '' }}</span></a>@endforeach
@endforeach @if (count($list->unmarked) > 6)</details>@endif</section>
