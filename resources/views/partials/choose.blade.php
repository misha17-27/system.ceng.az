{{-- Many things to tick in one field that opens like a list; closed, it says what is ticked. What is ticked stands first. The script only keeps these words up to date and looks through a long list. --}}
{{-- $name of the ticks, $options: text by value, $chosen: values, $none and $some: "nothing is chosen" and what is counted, $find and $nothing: what to look for and that there is no such --}}
@php($options = collect($options)->sortBy(fn (string $text, int|string $value) => ! in_array($value, $chosen)))
@php($ticked = $options->only($chosen))
<details class="pick" data-none="{{ $none }}" data-some="{{ $some }}"><summary><span>{{ $ticked->isEmpty() ? $none : "{$ticked->count()} {$some}: {$ticked->implode('; ')}" }}</span></summary>
<div>@if ($options->count() > 8)<input type="search" placeholder="{{ $find }}" aria-label="{{ $find }}" autocomplete="off" hidden><p class="hint" role="status" hidden>{{ $nothing }}</p>@endif
<div>@foreach ($options as $value => $text)<label class="check"><input type="checkbox" name="{{ $name }}[]" value="{{ $value }}" @checked($ticked->has($value))> <span>{{ $text }}</span></label>@endforeach</div></div></details>
<script src="{{ versioned('js/secim.js') }}" defer></script>
