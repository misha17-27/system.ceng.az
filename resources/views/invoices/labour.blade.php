{{-- How much of the price of these goods is their installation. The sums only for whoever sees what stands in the invoice. --}}
@if ($line->hasLabour())@php([$part, $work, $all] = [$line->labour, $line->labour->line, $line->total()])
<span class="hint">Qiymətə montaj da daxildir{{ $work ? ": {$work->code()} {$work->name}" : '' }}{{ $part->quantity === null ? '' : ($work ? ', ' : ': ').qty($part->quantity).' '.($work ?? $item)->unit }}{{ $priced && $part->amount !== null ? '. Montaj '.azn($part->amount).' AZN'.($all?->isGreaterThan($part->amount) ? ', material '.azn($all->minus($part->amount)).' AZN' : '') : '' }}</span>
@if ($priced && $part->amount === null)<span class="tag preparing plain">montajın məbləği yazılmayıb</span>
@elseif ($priced && $all && ! $all->isGreaterThan($part->amount))<span class="tag loss plain">montaj sətrin məbləğindən az olmalıdır</span>@endif @endif
