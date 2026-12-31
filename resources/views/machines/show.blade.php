@extends('layout')
@section('title', $machine->title())
@section('content')
@php([$user, $whose] = [auth()->user(), App\Support\Labour\Machines::owners($stays)])
<p class="crumb"><a href="{{ route('machines') }}">Texnika</a></p>
<div class="head"><h1>{{ $machine->title() }}</h1>@can('mark-workers')<a class="btn quiet" href="{{ route('machines.edit', $machine->id) }}">Düzəliş et</a>@endcan</div>
<dl class="facts"><div><dt>Kimindir?</dt><dd>@if ($machine->is_own)Bizimdir @elseif ($owner)<a href="{{ route('performers.show', $owner->id) }}">{{ $owner->name }}</a>@else İcarə @endif</dd></div>
@if ($machine->owner)<div><dt>Əsl sahibi</dt><dd>{{ $machine->owner }}</dd></div>@endif
@if ($machine->note)<div><dt>Qeyd</dt><dd>{{ $machine->note }}</dd></div>@endif
@if ($worked->isNotEmpty())<div><dt>Cəmi işləyib</dt><dd>{{ $worked->map(fn ($sum, $unit) => qty($sum)." {$unit}")->implode(', ') }}</dd></div>@endif</dl>
<section id="layiheler"><h2>Harada olub?</h2>
@if ($isElsewhereNow)<p class="note">İndi başqa layihədədir.</p>@endif
@if ($stays->isEmpty())<p class="empty">{{ $isElsewhere ? 'Sizin layihələrdə olmayıb, amma başqa layihədə olub.' : 'Hələ heç bir layihədə yazılmayıb. '.App\Support\Labour\Machines::begin($user) }}</p>
@else
<table class="grid"><thead><tr><th>Layihə</th><th>Bina</th><th>Gəlib</th><th>Gedib</th><th class="n">İşləyib</th></tr></thead><tbody>
@foreach ($stays as $deal)@php($time = $times[$deal->id])<tr><td class="what"><strong><a href="{{ route('deals.show', $deal->id) }}">{{ $deal->project->title() }}</a></strong>@if ($deal->performer)<span class="hint">{{ $whose[$deal->id] }}</span>@endif</td><td data-l="Bina">{{ $deal->site?->code ?? $deal::EVERYWHERE }}</td>
<td data-l="Gəlib">{{ $deal->came() }}</td><td data-l="Gedib">{{ $deal->gone() ?? 'hələ getməyib' }}</td>
<td class="n" data-l="İşləyib"><span>{{ qty($time->done) }} {{ $deal->unit }}@if ($time->waiting->isPositive())<br><span class="hint">təsdiq gözləyir: {{ qty($time->waiting) }}</span>@endif</span></td></tr>@endforeach</tbody></table>
@include('partials.pages', ['list' => $stays])
@if ($isElsewhere && ! $isElsewhereNow)<p class="hint">Başqa layihədə də olub.</p>@endif @endif</section>
@if ($canDrop && $user->marksWorkers())<section>@include('partials.danger', ['bag' => 'sil', 'action' => route('machines.drop', $machine->id), 'text' => 'Kartı sil', 'question' => 'Bu texnika heç bir layihədə yazılmayıb. Kart siyahıdan silinsin?', 'yes' => 'Bəli, sil', 'deletes' => true])</section>@endif
@endsection
