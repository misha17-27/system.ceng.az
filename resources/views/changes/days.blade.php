@extends('layout')
@section('title', "{$change->title()}: müddət və işlər")
@section('content')
{{-- By how many working days the contract moves, and what becomes of the works of the schedule. The days are written only while the request is counted, the works until it is decided. --}}
@php($page = route('changes.show', $change->id))
<p class="crumb"><a href="{{ $page }}">{{ $change->title() }}</a></p>
<h1>Müddət və işlər</h1><p class="hint">{{ $project->title() }}</p>
<form method="post" action="{{ route('changes.days', [$change->id, ...$works->onFirstPage() ? [] : ['sehife' => $works->currentPage()]]) }}">@csrf
@if ($works->hasPages())<button class="first" name="action" value="keep" tabindex="-1" aria-hidden="true">Yadda saxla</button>@endif
@include('partials.mark')
<section style="margin-top:22px"><h2>Müqavilənin müddəti</h2>
<dl class="facts"><div><dt>Son gün indi</dt><dd>{{ $contract->endsOn()->format('d.m.Y') }}</dd></div>
@if ($change->days)<div><dt>Bu dəyişikliklə</dt><dd>{{ $contract->endsOn(more: $change->days)->format('d.m.Y') }}, {{ $change::inDays($change->days) }}</dd></div>@endif</dl>
@if ($proposal > $change->days)<p class="note">İş qrafiki bu dəyişiklikdən sonra {{ $contract->endsOn(more: $proposal)->format('d.m.Y') }} tarixində bitəcək. Bu, müqavilənin son günündən {{ $proposal }} iş günü gecdir.@if ($isTyped) Müddəti uzatmaq lazımdırsa, aşağıda yazın.@endif</p>@endif
@if ($newLines)<p class="hint">Yeni mövqelər hələ qrafikdə yoxdur və onların vaxtı burada hesablanmayıb: {{ $newLines }}. Təsdiqdən sonra onları qrafikə əlavə edin.</p>@endif
@if ($isTyped)<div class="narrow left"><fieldset class="field @error('way') bad @enderror"><legend>Müqavilənin müddəti necə dəyişir?</legend>
@foreach (['longer' => 'Uzanır', 'shorter' => 'Qısalır', 'same' => 'Dəyişmir'] as $key => $word)<label class="check"><input type="radio" name="way" value="{{ $key }}" required @checked(old('way', $offered[0]) === $key)> {{ $word }}</label>@endforeach
@error('way')<p class="wrong" role="alert">{{ $message }}</p>@enderror</fieldset>
<div class="field @error('days') bad @enderror"><label for="days">Neçə iş günü?</label><input id="days" name="days" value="{{ old('days', $offered[1]) }}" inputmode="numeric" autocomplete="off" @error('days') autofocus @enderror>
<div class="hint">İş günləri: bazar ertəsindən şənbəyə qədər.</div>@error('days')<p class="wrong" role="alert">{{ $message }}</p>@enderror</div>
<div class="field @error('days_reason') bad @enderror"><label for="days_reason">Müddət niyə dəyişir?</label><input id="days_reason" name="days_reason" value="{{ old('days_reason', $change->days_reason) }}" maxlength="300" @error('days_reason') autofocus @enderror>
<div class="hint">Məsələn: əlavə iş, sifarişçi obyekti gec verib. Bunu sifarişçi də oxuyacaq.</div>@error('days_reason')<p class="wrong" role="alert">{{ $message }}</p>@enderror</div></div>
@elseif ($change->isCounting())<p class="hint">Müddəti birinci səhifədə yazmaq olar.</p>
@else<p class="hint">Sorğunun hesabı bitib, ona görə müddət burada dəyişmir. Onu dəyişmək üçün sorğunu yenidən hesablamağa qaytarın.</p>@endif</section>
<section><h2>Qrafikdəki işlər</h2>
@if ($days->schedule->endsOn() === null)<p class="empty">İş qrafiki hələ təsdiqlənməyib, ona görə bu dəyişiklik ona toxunmayacaq. Qrafiki təsdiqləyəndə yeni həcmləri orada yazın. <a href="{{ route('schedule', $project->id) }}">İş qrafikinə bax</a></p>
@elseif ($works->isEmpty() && $leaving->isEmpty())<p class="empty">Bu sorğunun mövqeləri üzrə qrafikdə dəyişən iş yoxdur.</p>@endif
@if ($works->isNotEmpty())<p>Yeni həcm və son gün indiki sürətlə hesablanıb. Lazımdırsa, düzəldin. İş artıq lazım deyilsə, həcminə 0 yazın: təsdiqdən sonra o, qrafikdən çıxacaq.</p>
@if ($errors->has('works.*'))<p class="note error" role="alert">Qırmızı xanaları düzəldin.</p>@endif
<table class="grid"><thead><tr><th>İş</th><th>İndiki plan</th><th class="n">Yeni həcm</th><th class="n">İlk gün</th><th class="n">Son gün</th></tr></thead><tbody>
@php($last = null)
@foreach ($works as $task)@php([$line, $unit, $of, [$volume, $starts, $ends], $done] = [$task->line, $task->line->unit, $lines[$task->estimate_line_id], $days->shown($task), $days->schedule->works[$task->id]->done])
@if ($of->count > 1 && $last !== $line->id)<tr><td class="what" colspan="5"><strong><span class="code">{{ $line->code() }}</span> {{ $line->name }}</strong><span class="hint">Mövqenin yeni həcmi: {{ qty($of->volume) }} {{ $unit }}. Onun {{ $of->count }} işi var, cəmi {{ qty($of->planned) }} {{ $unit }}.</span>
@if ($of->planned->isGreaterThan($of->volume))<span class="wrong">{{ qty($of->planned->minus($of->volume)) }} {{ $unit }} artıqdır: yeni həcmi işlər arasında özünüz bölün.</span>@elseif ($of->planned->isLessThan($of->volume))<span class="hint">{{ qty($of->volume->minus($of->planned)) }} {{ $unit }} hələ heç bir işə yazılmayıb: onu işlər arasında bölün.</span>@endif</td></tr>@endif
@php($last = $line->id)<tr><td class="what"><strong>{{ $task->title }}</strong>@if ($of->count === 1)<span class="hint"><span class="code">{{ $line->code() }}</span>{{ $line->name === $task->title ? '' : " {$line->name}" }}. Mövqenin yeni həcmi: {{ qty($of->volume) }} {{ $unit }}</span>@endif
@if ($done->isPositive())<span class="hint">Görülüb: {{ qty($done) }} {{ $unit }}</span>@endif @error("works.{$task->id}")<p class="wrong" role="alert">{{ $message }}</p>@enderror</td>
<td data-l="İndiki plan"><span class="hint">{{ qty($task->quantity) }} {{ $unit }}, {{ $task::days($task->starts_on, $task->ends_on) }}</span></td>
<td class="n edit">@include('partials.cell', ['key' => "works.{$task->id}.quantity", 'label' => "Yeni həcm, {$unit}", 'value' => $volume->isZero() ? '0' : box($volume)])</td>
<td class="n edit">@include('partials.cell', ['key' => "works.{$task->id}.starts_on", 'label' => 'İlk gün', 'value' => $starts, 'isDay' => true])</td>
<td class="n edit">@include('partials.cell', ['key' => "works.{$task->id}.ends_on", 'label' => 'Son gün', 'value' => $ends, 'isDay' => true])</td></tr>@endforeach</tbody></table>
@include('partials.pages', ['list' => $works, 'back' => 'Əvvəlki səhifə', 'next' => 'Növbəti səhifə', 'saves' => true])@endif
@if ($leaving->isNotEmpty())<p class="hint" style="margin-top:14px">Smetadan çıxan mövqelərin işləri qrafikdən özü çıxacaq: {{ $leaving->take(10)->map(fn ($task) => "“{$task->title}”")->implode(', ') }}@if ($leaving->count() > 10) və daha {{ $leaving->count() - 10 }}@endif.</p>@endif
@if ($dropped->isNotEmpty())<p class="note warning">Bu işlərin təsdiq gözləyən başqa düzəlişləri var: {{ $dropped->take(10)->map(fn ($task) => "“{$task->title}”")->implode(', ') }}@if ($dropped->count() > 10) və daha {{ $dropped->count() - 10 }}@endif. Dəyişiklik təsdiqlənəndə həmin düzəlişlər silinəcək.</p>@endif</section>
@if ($followers->isNotEmpty())<section><h2>Bunları gözləyən işlər də sürüşür</h2><p class="hint">Bu tarixləri sistem özü hesablayır. Yuxarıda nəsə dəyişsəniz, yadda saxladıqdan sonra onlar da yenidən hesablanacaq.</p>
<table class="grid"><thead><tr><th>İş</th><th>İndi</th><th>Olacaq</th></tr></thead><tbody>
@foreach ($followers->take(50) as $task)@php([, $starts, $ends] = $days->shown($task))<tr><td class="what"><strong>{{ $task->title }}</strong><span class="hint"><span class="code">{{ $task->line->code() }}</span></span></td>
<td data-l="İndi">{{ $task::days($task->starts_on, $task->ends_on) }}</td><td data-l="Olacaq"><strong>{{ date('d.m.Y', strtotime($starts)) }} – {{ date('d.m.Y', strtotime($ends)) }}</strong></td></tr>@endforeach</tbody></table>
@if ($followers->count() > 50)<p class="hint">Və daha {{ $followers->count() - 50 }} iş.</p>@endif</section>@endif
@if ($isTyped || $works->isNotEmpty())<div class="actions" style="margin-top:28px"><button class="btn" name="action" value="keep">Yadda saxla</button><a class="btn quiet" href="{{ $page }}">Geri</a></div>@else<div class="actions" style="margin-top:28px"><a class="btn quiet" href="{{ $page }}">Geri</a></div>@endif</form>
@endsection
