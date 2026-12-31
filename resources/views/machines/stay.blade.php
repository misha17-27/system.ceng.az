@extends('layout')
@section('title', $deal->said())
@section('content')
@php([$user, $open, $machine, $owner] = [auth()->user(), ! $project->isClosed() && ! $deal->isNever(), $deal->machine, $deal->performer])
@php([$sees, $amount] = [$user->seesWages() && $owner !== null, fn ($quantity) => qty($quantity)." {$deal->unit}"])
@php($rest = array_filter([$time->done->isPositive() ? $amount($time->done) : null, $time->waiting->isPositive() ? "təsdiq gözləyir: {$amount($time->waiting)}" : null]))
<p class="crumb"><a href="{{ route('deals', $project->id) }}">Ustalar və texnika</a></p>
<div class="head"><div><h1>{{ $machine->title() }}</h1><p class="hint"><a href="{{ route('machines.show', $machine->id) }}">Texnikanın kartı</a>. <a href="{{ route('projects.show', $project->id) }}">{{ $project->title() }}</a></p></div>
@if ($deal->isNever())<span class="tag">Silinib</span>@elseif ($deal->ends_on === null)<span class="tag active">Ərazidədir</span>@else<span class="tag">Gedib</span>@endif</div>
@includeWhen($open && $owner && ! $sees, 'deals.unpriced')
<dl class="facts"><div><dt>Kimindir?</dt><dd>@if ($owner)<a href="{{ route('performers.show', $owner->id) }}">{{ $owner->name }}</a>@else Bizimdir @endif</dd></div>
<div><dt>{{ $owner ? 'Haqqı' : 'Vaxtı' }}</dt><dd>{{ $owner ? $deal->kindName() : "{$deal->kindName()} yazılır" }}@if ($edits && ! $isTimed && $owner) <a href="{{ route('deals.edit', $deal->id) }}">Dəyiş</a>@endif</dd></div>
<div><dt>Bina</dt><dd>{{ $deal->site ? "{$deal->site->code} {$deal->site->name}" : $deal::EVERYWHERE }}</dd></div>
<div><dt>Gəlib</dt><dd>{{ $deal->came() }}</dd></div>
@if ($deal->isNever())<div><dt>Silinib</dt><dd>Gəlişi səhvən yazılmışdı. Bu səhifə yalnız köhnə sənədlər üçün qalır.</dd></div>@else<div><dt>Gedib</dt><dd>{{ $deal->gone() ?? 'hələ getməyib' }}</dd></div>
<div><dt>İşləyib</dt><dd>{{ $rest ? implode(', ', $rest) : 'hələ yazılmayıb' }}</dd></div>@endif
@if ($deal->operator)<div><dt>Operator</dt><dd>{{ $deal->operator }}</dd></div>@endif
<div><dt>Bizdən cavab verir</dt><dd>{{ $deal->responsible?->full_name ?? 'yazılmayıb' }}</dd></div>
@if ($owner && $deal->included() !== '')<div><dt>Qiymətə daxildir</dt><dd>{{ $deal->included() }}</dd></div>@endif</dl>
@if ($open && $time->done->isZero() && $time->waiting->isZero())<p class="hint">Neçə {{ $deal->unit }} işlədiyini iş icraçısı hər gün gündəlik hesabatda, “Texnika” bölməsində yazır.</p>@endif
@includeWhen($owner !== null, 'machines.earn')
@if ($edits)<div class="actions"><a class="btn quiet" href="{{ route('deals.edit', $deal->id) }}">Düzəliş et</a></div>@endif

@if ($sees)@php([$agreed, $sum] = [App\Support\Labour\Deals::agreed($row), $wages->debt($owner->id, $project->id)])
<section id="pul"><h2>Məbləğlər</h2><dl class="sums small">@if ($deal->kind === 'fixed')<div><dt>Razılaşılıb</dt><dd>@if ($agreed){{ azn($agreed) }} AZN @else<span class="unknown">məlum deyil</span>@endif</dd></div>@endif
<div><dt>Hesablanıb</dt><dd>@if ($row->unpriced && $row->accrued->isZero())<span class="unknown">məlum deyil</span>@else{{ azn($row->accrued) }} AZN @if ($row->unpriced)<span class="partial">natamam</span>@endif @endif</dd></div>
@if ($row->waiting->isPositive())<div><dt>Təsdiq gözləyir</dt><dd>{{ azn($row->waiting) }} AZN</dd></div>@endif</dl>
<dl class="sums small"><div><dt>Ödənilib</dt><dd>{{ azn($sum->paid) }} AZN</dd></div><div><dt>Borc</dt><dd>{{ azn($sum->debt) }} AZN</dd></div><div><dt>Artıq avans</dt><dd>{{ azn($sum->advance) }} AZN</dd></div></dl>
@if (count($sum->deals) > 1)<p class="hint">Ödəniş, borc və avans {{ $owner->name }} ilə bu layihədəki bütün razılaşmalar üzrə birlikdədir.</p>@endif
<p class="hint">Sahibinin invoysunu və ya qəbzini ödənişə əlavə edin. Onu ayrıca invoys kimi yazmayın: xərc iki dəfə sayılar.</p></section>
@include('deals.price')@endif
@include('deals.accruals')
@if ($days && ($days->isNotEmpty() || ! $days->onFirstPage()))<section id="vaxt"><h2>Nə vaxt işləyib?</h2><table class="grid"><thead><tr><th>Gün</th><th class="n">{{ $deal::QUANTITIES[$deal->kind] ?? 'Saat' }}</th><th>Hesabat</th></tr></thead><tbody>
@foreach ($days as $day)<tr><td data-l="Gün">{{ $day->report->work_date->format('d.m.Y') }}</td><td class="n" data-l="{{ $deal::QUANTITIES[$deal->kind] ?? 'Saat' }}">{{ $amount($day->quantity) }}</td><td data-l="Hesabat">@can('see-reports')<a href="{{ route('reports.show', $day->report_id) }}">{{ $day->report->title() }}</a>@else{{ $day->report->title() }}@endcan</td></tr>@endforeach</tbody></table>
@include('partials.pages', ['list' => $days])</section>@endif
@php($leaves = $open && $user->marksWorkers() && $deal->ends_on === null)
@if ($leaves || $canDrop)<section><div class="actions">@includeWhen($leaves, 'machines.go')
@if ($canDrop)@include('partials.danger', ['bag' => 'sil', 'action' => route('deals.drop', [$project->id, $deal->id]), 'text' => 'Sil', 'question' => "Səhvən yazılıb? {$machine->title()} bu layihədən silinəcək. ".($isTimed ? 'Onun vaxtı və haqqı geri götürülüb, köhnə sənədlər qalır.' : 'Onun vaxtı hələ yazılmayıb.'), 'yes' => 'Bəli, sil', 'mark' => $version, 'deletes' => true])@endif</div></section>@endif
@endsection
