@if ($need && ($item || $need->covered()->isPositive())) @include('items.need', ['unit' => $item->unit ?? $preset['unit']]) @endif
@if ($inStore)@if ($inStore->stock->at('stock')->isPositive())<p class="hint">Anbarda {{ qty($inStore->stock->at('stock')) }} {{ $item->unit }}. {{ $inStore->told($project) }}</p>@endif
@include('partials.input', ['name' => 'for_site_id', 'label' => 'Hansı bina üçün?', 'value' => $preset['for_site_id'] ?? '', 'options' => ['' => 'Binanı seçin'] + $project->sites->pluck('name', 'id')->all() + ['none' => 'Hələ bilinmir']])@endif
@include('partials.input', ['name' => 'quantity', 'label' => 'Nə qədər lazımdır'.($item ? ", {$item->unit}" : '').'?', 'value' => $preset['quantity'] ?? '', 'extra' => ['inputmode' => 'decimal', 'autocomplete' => 'off']])
@if ($need && ($need->asked()->isPositive() || $errors->has('excess_reason') || old('excess_reason')))
@if ($need->asked()->isPositive() && ! $errors->has('excess_reason'))<p class="note warning">Bu material artıq sifarişdə var. Yenə lazımdırsa, səbəbini yazın.</p>@endif
@include('partials.input', ['name' => 'excess_reason', 'label' => 'Səbəb', 'extra' => ['maxlength' => 300]])
@endif
@include('partials.input', ['name' => 'needed_on', 'label' => 'Hansı tarixə lazımdır?', 'type' => 'date', 'value' => $preset['needed_on'] ?? '', 'extra' => ['min' => today()->format('Y-m-d')]])
@include('partials.input', ['name' => 'note', 'label' => 'Qeyd', 'value' => $preset['note'] ?? '', 'optional' => true, 'extra' => ['maxlength' => 300]])
@include('partials.input', ['name' => 'photo', 'label' => 'Foto', 'type' => 'file', 'optional' => true, 'extra' => ['accept' => 'image/jpeg,image/png']])
