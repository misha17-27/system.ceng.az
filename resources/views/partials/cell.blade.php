{{-- "whose": the box belongs to this person. The blank placeholder tells the style for paper which of the boxes are empty. --}}
@php($id = str_replace('.', '-', $key))
<div class="field @error($key) bad @enderror"><label for="{{ $id }}">{{ $label }}</label>
<input id="{{ $id }}" name="{{ preg_replace('/\.([^.]+)/', '[$1]', $key) }}" value="{{ Arr::has(old(), $key) ? old($key) : $value }}" aria-label="{{ isset($whose) ? "{$whose}: {$label}" : $label }}" @isset($whose) placeholder=" " @endisset @isset($most) maxlength="{{ $most }}" @endisset @if ($isDay ?? false) type="date" @elseif ($number ?? true) inputmode="decimal" autocomplete="off" @endif @if (($errors->keys()[0] ?? null) === $key) autofocus @endif>
@error($key)<p class="wrong" role="alert">{{ $message }}</p>@enderror</div>
