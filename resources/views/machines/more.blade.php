{{-- What nobody has to write at the gate: it stands folded away until somebody wants it. --}}
@php($holds = $errors->any() ? (array) old('ticked', []) : array_keys(array_filter(App\Models\Deal::INCLUDED, fn ($what) => $deal->{"with_{$what}"}, ARRAY_FILTER_USE_KEY)))
@include('partials.input', ['name' => 'operator', 'label' => 'Operatorun adı', 'value' => $deal->operator, 'optional' => true, 'extra' => ['maxlength' => 150]])
@include('partials.input', ['name' => 'responsible_id', 'label' => 'Bizdən kim cavab verir?', 'value' => $deal->responsible_id, 'options' => ['' => 'Seçin'] + $people->mapWithKeys(fn ($person) => [$person->id => "{$person->full_name}, {$person->roleNames()}"])->all()])
@if ($hasPrice)<fieldset class="field"><legend>İcarə qiymətinə nə daxildir?</legend>@foreach (App\Models\Deal::INCLUDED as $what => $text)<label class="check"><input type="checkbox" name="ticked[]" value="{{ $what }}" @checked(in_array($what, $holds, true))> {{ $text }}</label>@endforeach
<p class="hint">Belə xərc sonra ayrıca yazılsa, sistem onun qiymətə daxil olduğunu xatırladacaq.</p></fieldset>@endif
