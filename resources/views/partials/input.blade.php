@php($type ??= 'text')
@php([$field, $at] = [preg_replace('/\.([^.]+)/', '[$1]', $name), str_replace('.', '-', $name)])
@php($first = ($errors->keys()[0] ?? null) === $name)
<div class="field @error($name) bad @enderror">
  <label for="{{ $at }}">{{ $label }} @if ($optional ?? false)<span class="hint">istəyə bağlı</span>@endif</label>
  @isset($options)
    <select id="{{ $at }}" name="{{ $field }}" @foreach ($extra ?? [] as $key => $text) {{ $key }}="{{ $text }}" @endforeach @if ($first) autofocus @endif>
      @foreach ($options as $key => $text)<option value="{{ $key }}" @selected((string) old($name, $value ?? '') === (string) $key)>{{ $text }}</option>@endforeach
    </select>
  @elseif(isset($textRows))
    <textarea id="{{ $at }}" name="{{ $field }}" rows="{{ $textRows }}" @foreach ($extra ?? [] as $key => $text) {{ $key }}="{{ $text }}" @endforeach @unless ($optional ?? false) required @endunless @if ($first) autofocus @endif>{{ old($name, $value ?? '') }}</textarea>
  @else
    <input id="{{ $at }}" name="{{ $field }}" type="{{ $type }}" @unless (in_array($type, ['password', 'file'])) value="{{ old($name, $value ?? '') }}" @endunless
      @foreach ($extra ?? [] as $key => $text) {{ $key }}="{{ $text }}" @endforeach @unless ($optional ?? false) required @endunless @if ($first) autofocus @endif>
  @endisset
  @if ($type === 'file' && $errors->any())<div class="hint">Fayl seçmişdinizsə, onu yenidən seçin.</div>@endif
  @isset($hint)<div class="hint">{{ $hint }}</div>@endisset
  @error($name)<p class="wrong" role="alert">{{ $message }}</p>@enderror
</div>
