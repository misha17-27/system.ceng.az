@extends('layout')
@section('title', 'Qrafikin təsdiqi')
@section('content')
@php($said = fn ($quantity, $from, $to, $unit) => qty($quantity)." {$unit}, {$from->format('d.m.Y')} – {$to->format('d.m.Y')}")
<p class="crumb"><a href="{{ route('schedule', $project->id) }}">İş qrafiki</a></p>
<h1>{{ $isFirst ? 'Qrafikin ilk təsdiqi' : 'Yeni qrafikin təsdiqi' }}</h1><p class="hint">{{ $project->title() }}</p>
<p>{{ $isFirst ? 'Təsdiqlədiyiniz tarixlər ilkin plan olacaq. Sonra dəyişsəniz də, ilkin plan saxlanılacaq.' : 'Dəyişikliklərə baxın. Təsdiqlədikdən sonra gecikmələr, alış günləri və xatırlatmalar yeni tarixlərə görə hesablanacaq. Verilmiş sifarişlər dəyişmir.' }}</p>
<dl class="sums small">@if ($schedule->endsOn())<div><dt>İndiki son gün</dt><dd>{{ $schedule->endsOn()->format('d.m.Y') }}</dd></div>@endif
<div><dt>{{ $isFirst ? 'Son gün' : 'Yeni son gün' }}</dt><dd>{{ $ends?->format('d.m.Y') ?? '–' }}</dd></div><div><dt>Dəyişən iş</dt><dd>{{ $changed->count() }}</dd></div></dl>
@if ($contract && $ends?->isAfter($contract->endsOn()))<p class="note warning">Qrafik müqavilənin müddətindən sonra bitir: müqavilə üzrə son gün {{ $contract->endsOn()->format('d.m.Y') }}. Müqavilənin müddəti özü dəyişmir, bunu sifarişçi ilə ayrıca razılaşdırın.</p>@endif
@if ($way)<p class="actions" style="align-items:center">@include('changes.from', ['source' => $way->key, 'change' => $way->change, 'mayAsk' => true])</p>@endif
@if ($problems)<div class="note error" role="alert"><strong>Təsdiqləmək olmaz:</strong><ul>@foreach (array_slice($problems, 0, 20) as $problem)<li><a href="{{ $problem->url }}">{{ $problem->text }}</a></li>@endforeach</ul>@if (count($problems) > 20)və daha {{ count($problems) - 20 }}@endif</div>@endif
<table class="grid" style="margin:20px 0 28px"><thead><tr><th>İş</th><th>İndiki plan</th><th>Yeni plan</th></tr></thead><tbody>
@foreach ($changed as $task)@php([$unit, $has, $before] = [$task->line->unit, $settled[$task->estimate_line_id][$task->id] ?? null, $settled[$task->estimate_line_id][App\Support\Schedule\LineProgress::OUTSIDE] ?? null])<tr><td class="what"><a href="{{ route('schedule.show', $task->id) }}">{{ $task->title }}</a><span class="hint"><span class="code">{{ $task->line->code() }}</span></span></td>
<td data-l="İndiki plan"><span class="hint">@if ($task->isInForce()){{ $said($task->quantity, $task->starts_on, $task->ends_on, $unit) }}@else yeni iş @endif</span></td><td data-l="Yeni plan">@if ($task->is_leaving)<span class="loss">qrafikdən çıxarılır</span>@else{{ $said($task->wanted('quantity'), $task->wanted('starts_on'), $task->wanted('ends_on'), $unit) }}@if ($has)<br><span class="hint">görülüb: {{ qty($has) }} {{ $unit }}</span>@elseif ($before && ! $task->isInForce())<br><span class="hint">əvvəl görülən {{ qty($before) }} {{ $unit }} bu işə daxil deyil</span>@endif @endif</td></tr>@endforeach</tbody></table>
@unless ($problems)<form class="narrow left" style="margin-bottom:0" method="post" action="{{ route('schedule.review', $project->id) }}">@csrf @include('partials.once')@include('partials.mark', ['version' => $schedule->mark()])
@unless ($isFirst)@include('partials.input', ['name' => 'reason', 'label' => 'Qrafik niyə dəyişir?', 'extra' => ['maxlength' => 300, 'placeholder' => 'Məsələn: suvaq işi yağışa görə gecikdi']])@endunless
<button class="btn">Qrafiki təsdiqlə</button></form>@endunless
<div class="actions" style="margin-top:28px">@include('partials.danger', ['bag' => 'sil', 'action' => route('schedule.review', $project->id), 'text' => 'Dəyişiklikləri sil', 'question' => $isFirst ? 'Hələ təsdiqlənməmiş bütün işlər qrafikdən silinəcək. Onları geri qaytarmaq olmayacaq.' : 'Təsdiq gözləyən bütün yeni həcm və tarixlər silinəcək, hələ təsdiqlənməmiş işlər qrafikdən çıxacaq. Qüvvədə olan plan qalacaq.', 'yes' => 'Bəli, sil', 'deletes' => true, 'mark' => $schedule->mark()])</div>
@endsection
