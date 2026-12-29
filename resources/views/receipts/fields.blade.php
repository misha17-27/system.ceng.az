@if ($need) @include('items.need', ['unit' => $item->unit]) @endif
@include('partials.input', ['name' => 'quantity', 'label' => 'Nə qədər gəlib'.($item ? ", {$item->unit}" : '').'?', 'extra' => ['inputmode' => 'decimal', 'autocomplete' => 'off']])
@if ($priced)@include('partials.input', ['name' => 'price', 'label' => '1 vahidin alış qiyməti, AZN', 'optional' => true, 'hint' => 'Bilmirsinizsə, boş saxlayın.', 'extra' => ['inputmode' => 'decimal', 'autocomplete' => 'off']])@endif
