{{-- "Kimindir?": ours, somebody out of the list, or a new name, whose card comes along with the machine. "isOurs": it may be ours. --}}
@include('partials.input', ['name' => 'whose', 'label' => 'Kimindir?', 'value' => $chosen, 'optional' => false, 'options' => ['' => 'Seçin'] + ($isOurs ? ['own' => 'Bizimdir'] : []) + $owners->all(), 'hint' => $chosenHint ?? null])
<details class="more" style="margin:0 0 18px" @if ($errors->hasAny(['name', 'phone', 'same']) || filled(old('name'))) open @endif><summary class="btn quiet">Sahibi siyahıda yoxdur</summary>
@include('partials.input', ['name' => 'name', 'label' => 'Sahibinin adı', 'optional' => true, 'extra' => ['maxlength' => 150, 'placeholder' => 'Məsələn: Elçin Quliyev']])
@if ($errors->has('same') && $alike->isNotEmpty())<fieldset class="field bad"><legend>Bu həmin adamdır?</legend>@foreach ($alike as $known)<label class="check"><input type="radio" name="same" value="{{ $known->id }}" @checked(old('same') === (string) $known->id)> Bəli: {{ $known->said() }}</label>@endforeach
<label class="check"><input type="radio" name="same" value="other" @checked(old('same') === 'other')> Xeyr, başqa adamdır</label><p class="wrong" role="alert">{{ $errors->first('same') }}</p></fieldset>@endif
@include('partials.input', ['name' => 'phone', 'label' => 'Telefon', 'type' => 'tel', 'optional' => true, 'extra' => ['maxlength' => 40]])</details>
