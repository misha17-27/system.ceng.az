@extends('layout')
@section('title', $task->title)
@section('content')
@php([$line, $unit, $gone] = [$task->line, $task->line->unit, $task->removed_in !== null])
@php($canEnd = $edits && ! $task->is_leaving && $work && $work->done->isPositive() && ! $work->isDone() && ! $work->isGone())
@php($plans = array_filter([
    'İlkin plan' => $task->first_quantity !== null ? [$task->first_quantity, $task->first_starts_on, $task->first_ends_on] : null,
    'Qüvvədə olan plan' => $task->isInForce() ? [$task->quantity, $task->starts_on, $task->ends_on] : null,
    'Yeni, təsdiq gözləyir' => $task->isChanged() && ! $task->is_leaving && ! $gone ? [$task->wanted('quantity'), $task->wanted('starts_on'), $task->wanted('ends_on')] : null,
]))
<p class="crumb"><a href="{{ route('schedule', $project->id) }}">İş qrafiki</a></p>
<div class="head"><div><h1>{{ $task->title }}</h1><p class="hint"><span class="code">{{ $line->code() }}</span> {{ $line->name === $task->title ? $line->chosenHint() : "{$line->name}. {$line->chosenHint()}" }}<br><a href="{{ route('projects.show', $project->id) }}">{{ $project->title() }}</a></p></div>@unless ($gone)@include('schedule.state', ['state' => $work?->state() ?? 'draft'])@endunless</div>
@if (! $canEnd && $errors->getBag('bitib')->any())<p class="note error" role="alert">{{ $errors->getBag('bitib')->first() }}</p>@endif

@if ($gone)<p class="note warning">Bu iş qrafikdən çıxarılıb (versiya {{ $task->removed_in }}).</p>
@elseif ($task->is_leaving)<p class="note warning">Qrafik təsdiqlənəndə bu iş ondan çıxarılacaq.</p>
@elseif ($line->isRemoved())<p class="note warning">Bu mövqe smetanın yeni versiyasında yoxdur. Sistem bu iş üzrə xəbərdarlıq etmir.{{ $edits ? ' İşi qrafikdən çıxarın.' : '' }}</p>
@elseif ($task->isChanged())<p class="note warning">{{ $work ? 'Yeni həcm və tarixlər təsdiq gözləyir. O vaxta qədər əvvəlki plan qüvvədədir.' : 'Bu iş hələ təsdiqlənməyib. Gecikmə və alış günləri qrafik təsdiqlənəndən sonra hesablanacaq.' }}</p>@endif

@if ($work && ! $gone && ! $work->isGone())<dl class="sums"><div><dt>{{ $work->countedTo()->format('d.m.Y') }} tarixinə qədər plan</dt><dd>{{ qty($work->planned()) }} {{ $unit }}</dd></div>
<div><dt>Təsdiqlənmiş iş</dt><dd>{{ qty($work->done) }} {{ $unit }}@if ($work->waiting->isPositive()) <span class="partial">daha {{ qty($work->waiting) }} {{ $unit }} təsdiq gözləyir</span>@endif</dd></div>
<div><dt>{{ $work->lag()->isNegative() ? 'Plandan irəli' : 'Geriləmə' }}</dt><dd class="{{ $work->lag()->isPositive() ? 'loss' : '' }}">{{ $work->lag()->isPositive() ? '−' : '' }}{{ qty($work->lag()->abs()) }} {{ $unit }}</dd></div>
<div><dt>Planın icrası</dt><dd>{{ $work->percent() !== null ? qty($work->percent()).'%' : ($task->starts_on->isToday() ? 'bu gün başlamalıdır' : ($task->starts_on->isFuture() ? 'hələ başlamamalıdır' : 'hələ bitən hissə olmamalıdır')) }}</dd></div></dl>@endif

<section style="margin-top:28px"><div class="head"><h2>Plan və fakt</h2>@if ($edits && ! $task->is_leaving && ! $line->isRemoved())<a class="btn" href="{{ route('schedule.edit', $task->id) }}">Düzəliş et</a>@endif</div>
<table class="grid"><thead><tr><th></th><th class="n">Həcm</th><th class="n">Başlama</th><th class="n">Bitmə</th></tr></thead><tbody>
@foreach ($plans as $name => [$quantity, $starts, $ends])<tr><td><strong>{{ $name }}</strong></td><td class="n" data-l="Həcm">{{ qty($quantity) }} {{ $unit }}</td><td class="n" data-l="Başlama">{{ $starts->format('d.m.Y') }}</td><td class="n" data-l="Bitmə">{{ $ends->format('d.m.Y') }}</td></tr>@endforeach
@if ($work)<tr><td><strong>Faktiki</strong></td><td class="n" data-l="Həcm">{{ qty($work->done) }} {{ $unit }}</td><td class="n" data-l="Başlama">{{ $work->begunOn() ? date('d.m.Y', strtotime($work->begunOn())) : 'başlanmayıb' }}</td><td class="n" data-l="Bitmə">{{ $work->finishedOn() ? date('d.m.Y', strtotime($work->finishedOn())) : 'bitməyib' }}</td></tr>
@if ($work->delay())<tr><td><strong>Gözlənilən</strong></td><td class="n" data-l="Həcm">{{ qty($work->quantity) }} {{ $unit }}</td><td class="n" data-l="Başlama">{{ $work->hasBegun() ? 'başlanıb' : $work->beginsOn()->format('d.m.Y') }}</td><td class="n loss" data-l="Bitmə">{{ $work->endsOn()->format('d.m.Y') }}, {{ $work->delay() }} iş günü gec</td></tr>@endif @endif</tbody></table>
<p style="margin-top:14px"><strong>Məsul:</strong> {{ $task->responsible->full_name }}@if ($task->executor)<br><strong>İcraçı:</strong> {{ $task->executor }}@endif @if ($task->resource)<br><strong>Tələb olunan resurs:</strong> {{ $task->resource }}@endif</p></section>

@if ($before->isNotEmpty() || $after->isNotEmpty() || $edits)<section><div class="head"><h2>Əvvəlki iş</h2>@if ($edits)<a class="btn quiet" href="{{ route('schedule.previous', $task->id) }}">Əvvəlki iş əlavə et</a>@endif</div>
@forelse ($before as $other)@php($its = $schedule->works->get($other->id))<div class="row"><strong><a href="{{ route('schedule.show', $other->id) }}">{{ $other->titleBeside($line->site_id) }}</a></strong><span class="hint">{{ $its && $its->isDone() ? 'bitib' : 'bitməlidir: '.$other->wanted('ends_on')->format('d.m.Y') }}@if ($its?->delay()), <span class="loss">gözlənilir: {{ $its->endsOn()->format('d.m.Y') }}</span>@endif</span>
@if ($edits)<form method="post" action="{{ route('schedule.unlink', [$task->id, $other->id]) }}">@csrf @method('delete')<button class="link">Asılılığı sil</button></form>@endif</div>
@empty<p class="empty">Bu iş başqa işin bitməsini gözləmir.</p>@endforelse
@if ($after->isNotEmpty())<h2 style="margin-top:28px">Bu işi gözləyən işlər</h2>
@foreach ($after as $other)@php($its = $schedule->works->get($other->id))<a class="row" href="{{ route('schedule.show', $other->id) }}"><strong>{{ $other->titleBeside($line->site_id) }}</strong><span class="hint">plan: {{ $other::days($other->wanted('starts_on'), $other->wanted('ends_on')) }}@if ($its?->delay())<br><span class="loss">yeni tarix: {{ $its->beginsOn()->format('d.m.Y') }} – {{ $its->endsOn()->format('d.m.Y') }}</span>@endif</span>@include('schedule.state', ['state' => $its?->state() ?? 'draft'])</a>
@endforeach @endif</section>@endif

@unless ($gone)<section id="materiallar"><div class="head"><h2>Lazım olan materiallar</h2>@if ($edits)<a class="btn quiet" href="{{ route('schedule.material', $task->id) }}">Material əlavə et</a>@endif</div>
@include('partials.said', ['at' => 'materiallar'])
@forelse ($materials as $row)@php([$item, $need] = [$row->item(), $needs->get($row->id)])<div class="task" style="grid-template-columns:minmax(0,1fr)"><div><h3><span class="code">{{ $item->code() }}</span> {{ $item->name }}</h3>
<p class="hint">{{ $row->isOwn() ? 'Bütün işə: işin həcmi qədər' : 'Bütün işə: '.qty($row->neededFor($task->quantity ?? $task->new_quantity))." {$item->unit}" }}. {{ $row->termsText() }}</p>
@if ($row->isGone())<p class="note warning">{{ $item->isRemoved() ? 'Bu material smetanın yeni versiyasında yoxdur' : 'Smetanın yeni versiyasında bu mövqe materialsızdır' }}. Sistem onu hesablamır.</p>@endif
@if ($need)<table class="grid"><thead><tr><th class="n">Lazımdır</th><th class="n">Yerindədir</th><th class="n">Yoldadır</th><th class="n">Alınmalıdır</th><th class="n">Sahədə lazımdır</th><th class="n">Son alış günü</th></tr></thead><tbody><tr>@include('schedule.need')<td class="n" data-l="Sahədə lazımdır">{{ $need->neededOn()->format('d.m.Y') }}</td><td class="n" data-l="Son alış günü"><span>{{ $need->buyBy()->format('d.m.Y') }}@if ($need->lacksTerm())<br><span class="unknown">çatdırılma müddəti yazılmayıb</span>@endif</span></td></tr></tbody></table>
@includeWhen(isset($kept[$item->ref()]), 'items.kept', ['kept' => $kept[$item->ref()] ?? null])
<p><span class="tag plain {{ $need->tone() }}">{{ $need::STATES[$need->state()] }}</span>@include('schedule.approval') @if ($need->asked->isPositive())<span class="hint">{{ qty($need->asked) }} {{ $item->unit }} üçün sifariş yazılıb, hələ təchizatçıya verilməyib</span>@endif</p>@endif
<div class="actions">@if ($asks && $need?->toAsk()->isPositive())<a class="btn quiet" href="{{ $need->askUrl($project) }}">Sifariş et</a>@endif @if ($edits)@unless ($row->isGone())<a class="btn quiet" href="{{ route('schedule.material', [$task->id, 'movqe' => $row->ref()]) }}">Müddətləri dəyiş</a>@endunless
@include('partials.danger', ['bag' => "material{$row->id}", 'action' => route('schedule.material.drop', [$task->id, $row->id]), 'text' => 'Çıxar', 'question' => 'Sistem bu materialı bu iş üçün hesablamayacaq. Sifarişlər olduğu kimi qalacaq.', 'yes' => 'Bəli, çıxar', 'deletes' => true, 'mark' => App\Http\Controllers\ScheduleTaskController::version($row->withoutRelations())])@endif</div></div></div>
@empty<p class="empty">Material yazılmayıb.{{ $edits ? ' İşə material lazımdırsa, əlavə edin: sistem onu nə vaxt almaq lazım olduğunu hesablayacaq.' : '' }}</p>@endforelse</section>@endunless

@if ($history->isNotEmpty())<section><h2>Tarixçə</h2>
@foreach ($history as ['version' => $version, 'change' => $change])<div class="row"><strong>Versiya {{ $version->number }}, {{ $version->created_at->format('d.m.Y') }}</strong><span class="hint">@include('schedule.change')<br>{{ $version->user->full_name }}{{ $version->reason ? ". Səbəb: {$version->reason}" : '' }}</span></div>@endforeach</section>@endif

@if ($edits)<div class="actions" style="margin-top:32px">@if ($task->is_leaving)<form method="post" action="{{ route('schedule.stay', $task->id) }}">@csrf<button class="btn quiet">Qrafikdə qalsın</button></form>@foreach ($errors->getBag('qalsin')->all() as $message)<p class="wrong" role="alert">{{ $message }}</p>@endforeach
@else @if ($canEnd)@include('schedule.finish')@endif
<details class="danger" id="cixar"><summary class="btn quiet">Qrafikdən çıxar</summary><form method="post" action="{{ route('schedule.leave', $task->id) }}">@csrf<input type="hidden" name="version" value="{{ $mark }}"><input type="hidden" name="layihe" value="{{ $project->id }}"><p>{{ $task->isInForce() ? 'İş qrafik təsdiqlənəndə çıxarılacaq. Onun hesabatları və sifarişləri olduğu kimi qalacaq.' : 'İş hələ təsdiqlənməyib, dərhal silinəcək.' }}</p><button class="btn bad">Bəli, çıxar</button></form></details>@endif</div>@endif
@endsection
