@include('partials.input', ['name' => 'quantity', 'label' => 'İnvoysda yazılan miqdar'.($item ? ", {$item->unit}" : ''), 'extra' => ['inputmode' => 'decimal', 'autocomplete' => 'off']])
@include('partials.input', ['name' => 'price', 'label' => '1 vahidin qiyməti, AZN', 'extra' => ['inputmode' => 'decimal', 'autocomplete' => 'off']])
