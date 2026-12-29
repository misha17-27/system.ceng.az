{{-- "Kiminlə?": somebody out of the list, or a new name. The card comes along with the terms. "chosen" is who they are with now. --}}
@php($chosen ??= null)
@if ($performers->isNotEmpty())@include('partials.input', ['name' => 'performer_id', 'label' => 'Kiminlə?', 'value' => $chosen, 'options' => ['' => 'Siyahıda yoxdur, adını yazacağam'] + $performers->all()])@endif
@include('partials.input', ['name' => 'name', 'label' => $performers->isEmpty() ? 'Kiminlə?' : 'Siyahıda yoxdursa, adı', 'optional' => $performers->isNotEmpty(), 'extra' => ['maxlength' => 150, 'placeholder' => 'Məsələn: Elşən Məmmədov']])
@if ($errors->has('same') && $alike->isNotEmpty())<fieldset class="field bad"><legend>Bu həmin adamdır?</legend>@foreach ($alike as $known)<label class="check"><input type="radio" name="same" value="{{ $known->id }}" @checked(old('same') === (string) $known->id)> Bəli: {{ $known->said() }}</label>@endforeach
<label class="check"><input type="radio" name="same" value="other" @checked(old('same') === 'other')> Xeyr, başqa adamdır</label><p class="wrong" role="alert">{{ $errors->first('same') }}</p></fieldset>@endif
@include('partials.input', ['name' => 'phone', 'label' => 'Telefon', 'type' => 'tel', 'optional' => true, 'extra' => ['maxlength' => 40], 'hint' => 'Telefonu siyahıda varsa, onun kartı götürüləcək.'])
@if ($kind !== 'month')@include('partials.input', ['name' => 'performer_kind', 'label' => 'Kimdir?', 'options' => App\Models\Performer::KINDS, 'hint' => 'Yeni adam üçün. Kim invoys göndərirsə, o təchizatçıdır və burada yazılmır.'])
@can('see-purchases')<p class="hint" style="margin-top:-10px"><a href="{{ route('suppliers') }}">Təchizatçılar</a></p>@endcan @endif
