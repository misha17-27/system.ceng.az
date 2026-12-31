{{-- Asks before something that is hard to take back, and as a rule for the reason: "noReason" leaves that out. "points" are listed under the question, each as a text or as a text with its link, and "isAsked" shows it open from the start. "isMain": it is the one thing to do on the page now. "agrees": a tick for what goes with it, as its name, its value and its text. --}}
@php($open = $errors->getBag($bag)->has('reason'))
<details class="danger" id="{{ $bag }}" @if ($open || ($isAsked ?? false)) open @endif><summary class="{{ ($isMain ?? false) ? 'btn' : 'btn quiet' }}">{{ $text }}</summary>
<form method="post" action="{{ $action }}">@csrf @isset($mark)<input type="hidden" name="version" value="{{ $mark }}">@endisset

<p>{{ $question }}</p>
@if ($points ?? [])<ul>@foreach ($points as $point)<li>@if (is_array($point))<a href="{{ $point[1] }}">{{ $point[0] }}</a>@else{{ $point }}@endif</li>@endforeach</ul>@endif
@if ($agrees ?? null)<label class="check" style="margin-bottom:18px"><input type="checkbox" name="{{ $agrees[0] }}" value="{{ $agrees[1] }}"><span>{{ $agrees[2] }}</span></label>@endif
@if ($deletes ?? false)@method('delete')
@elseif (! ($noReason ?? false))<div class="field @if ($open) bad @endif"><label for="why-{{ $bag }}">Səbəb</label><input id="why-{{ $bag }}" name="reason" value="{{ $open ? old('reason') : '' }}" maxlength="300" required>
@if ($open)<p class="wrong" role="alert">{{ $errors->getBag($bag)->first('reason') }}</p>@endif</div>@endif
<button class="btn bad">{{ $yes }}</button></form></details>
