@php($bag = $errors->getBag('bitib'))
<details class="danger" id="bitib" @if ($bag->any()) open @endif><summary class="btn quiet">İş bitib</summary><form method="post" action="{{ route('schedule.finish', $task->id) }}">@csrf @include('partials.once')<input type="hidden" name="version" value="{{ $done }}">
<p>Görülən iş: {{ qty($work->done) }} {{ $unit }}, plan: {{ qty($work->quantity) }} {{ $unit }}. Daha iş görülməyəcəksə, plan görülən həcmə bərabər olacaq və qalan həcmi başqa işə yazmaq mümkün olacaq.</p>
<div class="field @if ($bag->any()) bad @endif"><label for="why-bitib">Niyə planda yazılandan azdır?</label><input id="why-bitib" name="reason" value="{{ $bag->any() ? old('reason') : '' }}" maxlength="300" required>@foreach ($bag->all() as $message)<p class="wrong" role="alert">{{ $message }}</p>@endforeach</div>
<button class="btn bad">Bəli, iş bitib</button></form></details>
