<table class="grid"><thead><tr><th>Kod</th><th>Ad</th><th>Nə dəyişir</th></tr></thead><tbody>
@foreach ($list as $index)@php([$line, $row, $found, $price] = [$changes->line($index), $changes->rows[$index], $changes->differences($index), $changes->refusedPrice($index)])<tr>
<td class="code">@if ($line->code() !== $changes->code($index)){{ $line->code() }} → @endif{{ $changes->code($index) }}</td>
<td class="what"><strong>{{ $row['name'] }}</strong><span class="hint">{{ collect([$row['section'], $row['spec']])->filter()->implode(', ') }}</span>@include('estimates.former')</td>
<td class="what">@foreach ($found as $field => [$old, $new])<span>{{ $changes::FIELDS[$field] }}: {{ $changes::said($field, $old) }} → <b>{{ $changes::said($field, $new) }}</b>@if ($field === 'quantity') {{ $row['unit'] }} ({{ $changes::more($old, $new) }})@endif</span>@endforeach
@if (isset($found['quantity']) && ! $line->isRemoved() && $done = $changes->operations($line))<span class="hint">Var: {{ implode(', ', $done) }}</span>@endif
@if ($fate = $file?->fate($line))<span class="hint">{{ $fate }}</span>@endif
@if ($price !== null)<span class="hint">Faylda satış qiyməti {{ price($price) }}. Müqavilə qiyməti qalır: {{ price($line->sale_price) }}.</span>@endif
@if ($line->isRemoved())<span class="hint">Versiya {{ $line->removed_in }} ilə çıxarılmışdı{{ ($done = $changes->operations($line)) ? '. Var: '.implode(', ', $done) : '' }}</span>@elseif (! $found && $price === null)<span class="hint">Yalnız nömrə</span>@endif</td></tr>@endforeach</tbody></table>
