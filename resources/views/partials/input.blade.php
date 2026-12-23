@php($type ??= 'text')
@php($first = ($errors->keys()[0] ?? null) === $name)
<div class="field @error($name) bad @enderror">
  <label for="{{ $name }}">{{ $label }} @if ($optional ?? false)<span class="hint">istəyə bağlı</span>@endif</label>
  @isset($options)
    <select id="{{ $name }}" name="{{ $name }}" @if ($first) autofocus @endif>
      @foreach ($options as $key => $text)<option value="{{ $key }}" @selected((string) old($name, $value ?? '') === (string) $key)>{{ $text }}</option>@endforeach
    </select>
  @elseif(isset($textRows))
    <textarea id="{{ $name }}" name="{{ $name }}" rows="{{ $textRows }}" @foreach ($extra ?? [] as $key => $text) {{ $key }}="{{ $text }}" @endforeach @unless ($optional ?? false) required @endunless @if ($first) autofocus @endif>{{ old($name, $value ?? '') }}</textarea>
  @else
    <input id="{{ $name }}" name="{{ $name }}" type="{{ $type }}" @unless (in_array($type, ['password', 'file'])) value="{{ old($name, $value ?? '') }}" @endunless
      @foreach ($extra ?? [] as $key => $text) {{ $key }}="{{ $text }}" @endforeach @unless ($optional ?? false) required @endunless @if ($first) autofocus @endif>
  @endisset
  @if ($type === 'file' && $errors->any())<div class="hint">Fayl seçmişdinizsə, onu yenidən seçin.</div>@endif
  @isset($hint)<div class="hint">{{ $hint }}</div>@endisset
  @error($name)<p class="wrong" role="alert">{{ $message }}</p>@enderror
</div>
