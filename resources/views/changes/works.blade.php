{{-- The works of the schedule: those of the request and those that wait for them. As long as nothing is decided it is counted anew from the schedule of today, later it is what came into force with the request. --}}
@if ($works->isNotEmpty())@php([$isOpen, $said] = [$change->isOpen(), fn (array $plan, string $unit) => qty($plan[0])." {$unit}, ".date('d.m.Y', strtotime($plan[1])).' – '.date('d.m.Y', strtotime($plan[2]))])
<section id="isler"><h2>İş qrafikində dəyişənlər</h2>
@include('partials.said', ['at' => 'isler'])
<table class="grid"><thead><tr><th>İş</th><th>{{ $isOpen ? 'İndi' : 'Əvvəl' }}</th><th>{{ $isOpen ? 'Olacaq' : 'Oldu' }}</th></tr></thead><tbody>
@foreach ($works as $one)<tr><td class="what"><strong>{{ $one->title }}</strong><span class="hint"><span class="code">{{ $one->code }}</span>{{ $one->waits ? ' Başqa işi gözləyir, ona görə sürüşür' : '' }}</span></td>
<td data-l="{{ $isOpen ? 'İndi' : 'Əvvəl' }}">{{ $said($one->was, $one->unit) }}</td><td data-l="{{ $isOpen ? 'Olacaq' : 'Oldu' }}">@if ($one->now === null)<span class="loss">{{ $isOpen ? 'qrafikdən çıxacaq' : 'qrafikdən çıxıb' }}</span>@else<strong>{{ $said($one->now, $one->unit) }}</strong>@endif</td></tr>@endforeach</tbody></table>
@include('partials.pages', ['list' => $works, 'back' => 'Əvvəlki səhifə', 'next' => 'Növbəti səhifə'])
@if ($turn->may('days'))
@if (($late = $check->days()->contractDays()) > $change->days)<p class="note warning">Qrafik {{ $contract->endsOn(more: $late)->format('d.m.Y') }} tarixində bitəcək, müqavilə isə {{ $contract->endsOn(more: $change->days)->format('d.m.Y') }} tarixində bitir.</p>@endif
@if (($dropped = $check->days()->dropped())->isNotEmpty())<p class="note warning">Bu işlərin təsdiq gözləyən başqa düzəlişləri var: {{ $dropped->take(10)->map(fn ($task) => "“{$task->title}”")->implode(', ') }}@if ($dropped->count() > 10) və daha {{ $dropped->count() - 10 }}@endif. Dəyişiklik təsdiqlənəndə həmin düzəlişlər silinəcək.</p>@endif
<div class="actions" style="margin-top:14px"><a class="btn quiet" href="{{ route('changes.days', $change->id) }}">Müddət və işlər</a></div>@endif</section>@endif
