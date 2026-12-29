@php($own = $item && $item->ref() === $task->line->ref())
@php($days = fn (string $field) => $row && $row->$field ? $row->$field : ($row && $field === 'delivery_days' && $row->$field !== null ? '0' : ''))
@php($more = ['days_before' => 'İşdən neçə iş günü əvvəl sahədə olmalıdır?', 'acceptance_days' => 'Qəbul və yoxlama, iş günü', 'approval_days' => 'Sifarişçinin təsdiqi, iş günü', 'reserve_days' => 'Ehtiyat, iş günü'])
<input type="hidden" name="version" value="{{ $mark }}">
@if ($own)<p>Bu, işin özünün materialıdır: işin həcmi qədər lazımdır.</p>
@else @include('partials.input', ['name' => 'quantity', 'label' => 'Bütün işə nə qədər lazımdır'.($item ? ", {$item->unit}" : '').'?', 'value' => box($row?->neededFor($task->wanted('quantity'))), 'extra' => ['inputmode' => 'decimal', 'autocomplete' => 'off'], 'hint' => 'İşin həcmi: '.qty($task->wanted('quantity'))." {$task->line->unit}. Sonra işin həcmi dəyişsə, material da o qədər artacaq və ya azalacaq."])@endif
@include('partials.input', ['name' => 'delivery_days', 'label' => 'Çatdırılma neçə iş günü çəkir?', 'optional' => true, 'value' => $days('delivery_days'), 'extra' => ['inputmode' => 'numeric', 'autocomplete' => 'off'], 'hint' => 'Sifarişdən material sahəyə gələnə qədər. Bilmirsinizsə, boş saxlayın.'])
<details class="more" style="margin-bottom:18px" @if (collect($more)->keys()->contains(fn ($field) => $days($field) !== '' || $errors->has($field) || filled(old($field)))) open @endif><summary class="btn quiet">Başqa müddətlər</summary>
@foreach ($more as $term => $question)@include('partials.input', ['name' => $term, 'label' => $question, 'optional' => true, 'value' => $days($term), 'hint' => null, 'extra' => ['inputmode' => 'numeric', 'autocomplete' => 'off']])@endforeach</details>
@php($button = 'Yadda saxla')
