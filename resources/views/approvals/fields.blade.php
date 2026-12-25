<h2 style="margin-top:28px">Nə təklif edirsiniz?</h2>
@include('approvals.describe', ['unit' => $item?->unit])
<h2 style="margin-top:28px">Nə qədər və nə vaxta?</h2>
@include('partials.input', ['name' => 'quantity', 'label' => 'Cəmi nə qədər lazımdır'.($item ? ", {$item->unit}" : ''), 'value' => $quantity, 'hint' => 'Artıq alınan da daxil olmaqla. Sifarişçi razı olandan sonra bundan çox almaq olmayacaq.', 'extra' => ['inputmode' => 'decimal', 'autocomplete' => 'off']])
@error('lines')<p class="note error" role="alert">{{ $message }}</p>@enderror
@if ($rows->isNotEmpty())<fieldset class="field"><legend>Eyni material başqa yerlərdə də var</legend><p class="hint">Eyni məhsul olacaqsa, işarələyin: sifarişçi bir dəfə cavab verəcək.</p>
@foreach ($rows as $row)@php($key = "lines.{$row->item->ref()}")<div class="also"><label class="check"><input type="checkbox" name="lines[{{ $row->item->ref() }}][on]" value="1" @checked(old() ? old("{$key}.on") : $row->on)> <span><span class="code">{{ $row->item->code() }}</span> {{ $row->item->name }} <span class="hint">{{ $row->item->hint() }}</span></span></label>
@include('partials.cell', ['key' => "{$key}.quantity", 'label' => "Cəmi nə qədər, {$row->item->unit}", 'value' => $row->quantity])</div>@endforeach</fieldset>@endif
@include('partials.input', ['name' => 'decide_by', 'label' => 'Sifarişçi hansı günə qədər cavab verməlidir?', 'type' => 'date', 'value' => $approval->decide_by?->format('Y-m-d'), 'extra' => ['min' => today()->format('Y-m-d')]])
@include('partials.input', ['name' => 'effect', 'label' => 'Cavab gecikərsə, nə olacaq?', 'value' => $approval->effect, 'optional' => true, 'hint' => 'Sifarişçi bunu görəcək.', 'extra' => ['maxlength' => 300]])
@include('partials.input', ['name' => 'note', 'label' => 'Sifarişçi üçün qeyd', 'value' => $approval->note, 'optional' => true, 'textRows' => 2, 'extra' => ['maxlength' => 1000]])
