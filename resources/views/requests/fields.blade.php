@if ($need) @include('items.need', ['unit' => $item->unit]) @endif
@include('partials.input', ['name' => 'quantity', 'label' => 'Nə qədər lazımdır'.($item ? ", {$item->unit}" : '').'?', 'extra' => ['inputmode' => 'decimal', 'autocomplete' => 'off']])
@if ($need && ($need->requested->isPositive() || $errors->has('excess_reason') || old('excess_reason')))
@if ($need->requested->isPositive() && ! $errors->has('excess_reason'))<p class="note warning">Bu material artıq sifarişdə var. Yenə lazımdırsa, səbəbini yazın.</p>@endif
@include('partials.input', ['name' => 'excess_reason', 'label' => 'Səbəb', 'extra' => ['maxlength' => 300]])
@endif
@include('partials.input', ['name' => 'needed_on', 'label' => 'Hansı tarixə lazımdır?', 'type' => 'date', 'extra' => ['min' => today()->format('Y-m-d')]])
@include('partials.input', ['name' => 'note', 'label' => 'Qeyd', 'optional' => true, 'extra' => ['maxlength' => 300]])
@include('partials.input', ['name' => 'photo', 'label' => 'Foto', 'type' => 'file', 'optional' => true, 'extra' => ['accept' => 'image/jpeg,image/png']])
