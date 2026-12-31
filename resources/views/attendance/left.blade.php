{{-- "İşdən çıxıb". It stands in the same form, so that nothing that was chosen for the others is lost. --}}
<details class="danger" id="getdi" style="margin-top:20px" @if ($errors->hasAny(['left_id', 'left_on']) || filled(old('left_id'))) open @endif><summary class="btn quiet">İşdən çıxıb</summary>
<p>Adam bu layihədə daha işləmir? Onu və son iş gününü seçin: bu layihədəki bütün razılaşmalarına son gün yazılacaq. Qayıtsa, yeni razılaşma yazılır.</p>
@include('partials.input', ['name' => 'left_id', 'label' => 'Kim?', 'options' => ['' => 'Seçin'] + $sheet->rows->map(fn (object $row) => $row->performer->said())->all()])
<div class="field @error('left_on') bad @enderror"><label for="left_on">Son iş günü</label><input id="left_on" name="left_on" type="date" value="{{ old('left_on') ?? $day->format('Y-m-d') }}" max="{{ today()->format('Y-m-d') }}" @if (($errors->keys()[0] ?? null) === 'left_on') autofocus @endif>@error('left_on')<p class="wrong" role="alert">{{ $message }}</p>@enderror</div>
@error('taken')<label class="check" style="margin-bottom:18px"><input type="checkbox" name="taken" value="{{ $message }}"><span>{{ App\Support\Labour\Deals::TAKES }}</span></label>@enderror
<button class="btn bad" name="action" value="left">Bəli, çıxıb</button></details>
