@extends('layout')
@section('title', $deal->said())
@section('content')
@php([$user, $open, $performer] = [auth()->user(), ! $project->isClosed(), $deal->performer])
@php([$sees, $amount] = [$user->seesWages(), fn ($quantity) => qty($quantity)." {$deal->unit}"])
<p class="crumb"><a href="{{ route('deals', $project->id) }}">Ustalar və texnika</a></p>
<div class="head"><div><h1>{{ $performer->name }}</h1><p class="hint"><a href="{{ route('performers.show', $performer->id) }}">{{ $performer->trade() }}</a>. <a href="{{ route('projects.show', $project->id) }}">{{ $project->title() }}</a></p></div>
@if ($deal->hasEnded() || ! $open)<span class="tag">Bitib</span>@elseif ($deal->starts_on->isFuture())<span class="tag preparing">Hələ başlamayıb</span>@elseif ($deal->ends_on?->isToday())<span class="tag preparing">Bu gün son iş günüdür</span>@else<span class="tag active">İşləyir</span>@endif</div>
@if ($deal->isUnknown())<p class="note warning">Şərtlər yazılmayıb: haqqının necə hesablandığı bilinmir. Ərazidə olduğu günlər qeyd olunur.@unless ($edits) Şərtləri layihə rəhbəri yazır.@endunless</p>
@elseif ($open && ! $sees && (App\Support\Money\Wages::lacksPrice($row) || $row->unpriced))<p class="note warning" id="qiymet">{{ $row->rates ? 'Bəzi hesablamaların məbləği məlum deyil.' : 'Qiymət hələ yazılmayıb.' }} {{ App\Support\Labour\Undone::OTHERS['wage_price'] }}</p>@endif
<dl class="facts"><div><dt>Haqqı</dt><dd>{{ $deal->kindName() }}@if ($deal->month_rule), {{ App\Support\Text::lower($deal::MONTH_RULES[$deal->month_rule]) }}@endif</dd></div>
@if ($deal->line)<div><dt>Smetada</dt><dd><span class="code">{{ $deal->line->code() }}</span> {{ $deal->line->name }}@if ($deal->line->isRemoved()) <span class="partial">smetadan çıxarılıb</span>@endif</dd></div>@endif
@if ($deal->title)<div><dt>Nə iş görür?</dt><dd>{{ $deal->title }}</dd></div>@endif
<div><dt>Bina</dt><dd>{{ $deal->site ? "{$deal->site->code} {$deal->site->name}" : $deal::EVERYWHERE }}</dd></div>
<div><dt>Günlər</dt><dd>{{ $deal->days() }}</dd></div>
<div><dt>Bizdən cavab verir</dt><dd>{{ $deal->responsible?->full_name ?? 'yazılmayıb' }}</dd></div>
@if ($deal->kind === 'volume')<div><dt>Razılaşılan həcm</dt><dd>{{ $deal->quantity === null ? 'yazılmayıb' : $amount($deal->quantity) }}</dd></div>
<div><dt>Hesablanan həcm</dt><dd>{{ $amount($row->done) }}@if ($beyond = App\Support\Labour\Deals::beyond($row)) <span class="partial">razılaşmadan çox: {{ $amount($beyond) }}</span>@endif</dd></div>
@if (Brick\Math\BigDecimal::of($deal->settled_quantity)->isPositive())<div><dt>Əvvəl hesablaşılıb</dt><dd>{{ $amount($deal->settled_quantity) }}</dd></div>@endif
@if ($ahead = App\Support\Labour\Deals::remaining($row))<div><dt>İşin qalan hissəsi</dt><dd>{{ $amount($ahead) }}</dd></div>@endif @endif
@if ($partners->isNotEmpty())<div><dt>Eyni işi bölüşür</dt><dd>@foreach ($partners as $partner)<a href="{{ route('deals.show', $partner->id) }}">{{ $partner->performer->name }}</a>@if (! $loop->last), @endif @endforeach</dd></div>@endif</dl>
@if ($room && ! ($deal->isCompared() && $wages->jobs[$deal->job_id]->accepted->isZero() && $room->over->isZero()))<p class="hint">@unless ($deal->isCompared())Ölçü vahidi fərqlidir, hesabatla tutuşdurulmur. @endunless{{ $room->text }}</p>@endif
@include('deals.earn')
@if ($edits)<div class="actions">@if ($deal->isUnknown())<a class="btn" href="{{ route('deals.edit', $deal->id) }}">Şərtləri yaz</a>@else<a class="btn quiet" href="{{ route('deals.edit', $deal->id) }}">Düzəliş et</a><a class="btn quiet" href="{{ route('deals.create', [$project->id, 'kimi' => $deal->id]) }}">Eyni şərtlərlə daha biri</a>@endif</div>@endif

@if ($sees && ! $deal->isUnknown())@php([$agreed, $sum] = [App\Support\Labour\Deals::agreed($row), $wages->debt($performer->id, $project->id)])
<section id="pul"><h2>Məbləğlər</h2><dl class="sums small"><div><dt>Razılaşılıb</dt><dd>@if ($agreed){{ azn($agreed) }} AZN @elseif ($row->kind === 'fixed' || $deal->quantity !== null)<span class="unknown">məlum deyil</span>@else<span class="hint">yoxdur</span>@endif</dd></div>
<div><dt>Hesablanıb</dt><dd>{{ azn($row->accrued) }} AZN @if ($row->unpriced)<span class="partial">natamam: qiymət yazılmayıb</span>@endif</dd></div>
@if ($row->waiting->isPositive())<div><dt>Təsdiq gözləyir</dt><dd>{{ azn($row->waiting) }} AZN</dd></div>@endif
@if ($row->deducted->isPositive())<div><dt>Təchizatçının invoysundadır</dt><dd>{{ azn($row->deducted) }} AZN</dd></div>@endif
@if ($row->held->isPositive())<div><dt>İnvoys bölünənə qədər sayılmır</dt><dd>{{ azn($row->held) }} AZN</dd></div>@endif</dl>
<dl class="sums small"><div><dt>Ödənilib</dt><dd>{{ azn($sum->paid) }} AZN</dd></div><div><dt>Borc</dt><dd>{{ azn($sum->debt) }} AZN</dd></div><div><dt>Artıq avans</dt><dd>{{ azn($sum->advance) }} AZN</dd></div></dl>
@if (count($sum->deals) > 1)<p class="hint">Ödəniş, borc və avans onun bu layihədəki bütün razılaşmaları üzrə birlikdədir.</p>@endif</section>@endif
@includeWhen($sees && ! $deal->isUnknown(), 'deals.price')
@includeWhen($deal->stages->isNotEmpty(), 'deals.stages')
@include('deals.accruals')
@include('deals.montage')

@php($canLeave = $open && $user->marksWorkers() && ($deal->ends_on === null || $deal->ends_on->isFuture()))
@if ($canLeave || $canDrop)<section><div class="actions">
@if ($canLeave)@php($bag = $errors->getBag('getdi'))<details class="danger" id="getdi" @if ($bag->any()) open @endif><summary class="btn quiet">İşdən çıxıb</summary>
<form method="post" action="{{ route('deals.leave', $deal->id) }}">@csrf<p>{{ $performer->name }} bu layihədə daha işləmir? Onun bu layihədəki bütün razılaşmalarına son gün yazılacaq. Qayıtsa, yeni razılaşma yazılır.</p>
<div class="field @if ($bag->has('day')) bad @endif"><label for="last-day">Son iş günü</label><input id="last-day" type="date" name="day" value="{{ $bag->any() ? old('day') : today()->format('Y-m-d') }}" max="{{ today()->format('Y-m-d') }}" required>
@if ($bag->has('day'))<p class="wrong" role="alert">{{ $bag->first('day') }}</p>@endif</div>
@if ($bag->has('taken'))<label class="check" style="margin-bottom:18px"><input type="checkbox" name="taken" value="{{ $bag->first('taken') }}"><span>{{ App\Support\Labour\Deals::TAKES }}</span></label>@endif
<button class="btn bad">Bəli, çıxıb</button></form></details>@endif
@if ($canDrop)@include('partials.danger', ['bag' => 'sil', 'action' => route('deals.drop', [$project->id, $deal->id]), 'text' => 'Razılaşmanı sil', 'question' => 'Razılaşma səhvən yazılıb? Onun üzrə hələ heç nə hesablanmayıb və ödənilməyib. Silinsin?', 'yes' => 'Bəli, sil', 'mark' => $version, 'deletes' => true, 'isAsked' => $errors->has('taken'), 'agrees' => $marked === null ? null : ['taken', $marked->mark, "Onun qeyd olunan günləri də silinsin: {$marked->text}"]])@endif</div></section>@endif
@endsection
