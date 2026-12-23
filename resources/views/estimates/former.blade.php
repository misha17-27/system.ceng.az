@php($offers = $changes->isCertain($index) ? collect() : $changes->offers($index))
@if ($offers->isNotEmpty())@php($key = "links.{$index}")
<div class="field pair @error($key) bad @enderror"><label for="link{{ $index }}">Bu, əvvəlki hansı mövqedir?</label>
<select id="link{{ $index }}" name="links[{{ $index }}]"><option value="0">Yeni mövqedir</option>@foreach ($offers as $former)<option value="{{ $former->id }}" @selected((string) old($key, $changes->line($index)?->id) === (string) $former->id)>{{ $former->code() }} {{ Str::limit(collect([$former->name, $former->spec])->filter()->implode(', '), 90) }}, {{ qty($former->quantity) }} {{ $former->unit }}{{ $changes->remark($index, $former) }}</option>@endforeach</select>
@error($key)<p class="wrong" role="alert">{{ $message }}</p>@enderror</div>@endif
