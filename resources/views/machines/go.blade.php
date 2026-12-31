{{-- "Getdi": the day and the minute stand there already. It is on the page of the machine and beside each of them in the list of the project, so every form has a name of its own. --}}
@php($bag = $errors->getBag("getdi{$deal->id}"))
<details class="danger" id="getdi{{ $deal->id }}" @if ($bag->any()) open @endif><summary class="btn quiet">Getdi</summary>
<form method="post" action="{{ route('deals.leave', $deal->id) }}">@csrf<p>{{ $deal->machine->title() }} bu layihədən gedib?</p>
<div class="field @if ($bag->has('gone_on')) bad @endif"><label for="gone-on-{{ $deal->id }}">Hansı gün gedib?</label><input id="gone-on-{{ $deal->id }}" type="date" name="gone_on" value="{{ $bag->any() ? old('gone_on') : today()->format('Y-m-d') }}" max="{{ today()->format('Y-m-d') }}" required>
@if ($bag->has('gone_on'))<p class="wrong" role="alert">{{ $bag->first('gone_on') }}</p>@endif</div>
<div class="field @if ($bag->has('gone_at')) bad @endif"><label for="gone-at-{{ $deal->id }}">Saat neçədə?</label><input id="gone-at-{{ $deal->id }}" type="time" name="gone_at" value="{{ $bag->any() ? old('gone_at') : now()->format('H:i') }}" required>
@if ($bag->has('gone_at'))<p class="wrong" role="alert">{{ $bag->first('gone_at') }}</p>@endif</div><button class="btn bad">Bəli, gedib</button></form></details>
