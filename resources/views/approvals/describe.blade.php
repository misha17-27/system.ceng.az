{{-- What the customer reads about one product. --}}
@include('partials.input', ['name' => 'product', 'label' => 'Məhsulun adı', 'value' => $product->name, 'optional' => true, 'hint' => 'Yazmasanız, materialın adı götürüləcək.', 'extra' => ['maxlength' => 300]])
@include('partials.input', ['name' => 'brand', 'label' => 'Marka', 'value' => $product->brand, 'optional' => true, 'extra' => ['maxlength' => 150]])
@include('partials.input', ['name' => 'model', 'label' => 'Model', 'value' => $product->model, 'optional' => true, 'extra' => ['maxlength' => 150]])
@include('partials.input', ['name' => 'colour', 'label' => 'Rəng', 'value' => $product->colour, 'optional' => true, 'extra' => ['maxlength' => 100]])
@include('partials.input', ['name' => 'size', 'label' => 'Ölçü', 'value' => $product->size, 'optional' => true, 'extra' => ['maxlength' => 100, 'placeholder' => 'Məsələn: 60 × 60 sm']])
@include('partials.input', ['name' => 'spec', 'label' => 'Texniki göstəricilər', 'value' => $product->spec, 'optional' => true, 'textRows' => 3, 'extra' => ['maxlength' => 1000]])
@if (auth()->user()->seesAgreedPrices())@include('partials.input', ['name' => 'agreed_price', 'label' => 'Sifarişçi ilə razılaşdırılan qiymət, AZN'.($unit ? ", 1 {$unit} üçün" : ''), 'value' => box($product->price), 'optional' => true, 'hint' => 'Yalnız qiyməti də razılaşdırırsınızsa yazın. Sifarişçi onu görəcək və bundan baha almaq olmayacaq.', 'extra' => ['inputmode' => 'decimal', 'autocomplete' => 'off']])@endif
