@php($id = str_replace('.', '-', $key))
<div class="field @error($key) bad @enderror"><label for="{{ $id }}">{{ $label }}</label>
<input id="{{ $id }}" name="{{ preg_replace('/\.([^.]+)/', '[$1]', $key) }}" value="{{ Arr::has(old(), $key) ? old($key) : $value }}" aria-label="{{ $label }}" @isset($most) maxlength="{{ $most }}" @endisset @if ($isDay ?? false) type="date" @elseif ($number ?? true) inputmode="decimal" autocomplete="off" @endif @if (($errors->keys()[0] ?? null) === $key) autofocus @endif>
@error($key)<p class="wrong" role="alert">{{ $message }}</p>@enderror</div>
