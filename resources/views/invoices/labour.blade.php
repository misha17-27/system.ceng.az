{{-- How much of the price of these goods is their installation. The sums, and why they are other ones now, only for whoever sees what stands in the invoice. --}}
@if ($line->hasLabour())@php([$part, $work, $all] = [$line->labour, $line->labour->line, $line->total()])
<span class="hint">Qiymətə montaj da daxildir{{ $work ? ": {$work->code()} {$work->name}" : '' }}{{ $part->quantity === null ? '' : ($work ? ', ' : ': ').qty($part->quantity).' '.($work ?? $item)->unit }}{{ $priced && $part->amount !== null ? '. Montaj '.azn($part->amount).' AZN'.($all?->isGreaterThan($part->amount) ? ', material '.azn($all->minus($part->amount)).' AZN' : '') : '' }}</span>
@if ($priced && $part->amount === null)<span class="tag preparing plain">montajın məbləği yazılmayıb</span>
@elseif ($priced && $all && ! $all->isGreaterThan($part->amount))<span class="tag loss plain">montaj sətrin məbləğindən az olmalıdır</span>@endif @endif
@if ($priced && $line->labour?->reason !== null)@php([$last, $before] = [$line->labour, App\Support\Labour\Mounting::before($line)])
<span class="hint">{{ $line->hasLabour() ? '' : 'Qiymətdə montaj yoxdur. ' }}Dəyişdirdi: {{ $line->labours->last()->user->full_name }}, {{ $last->created_at->format('d.m.Y') }}.{{ $before === '' ? '' : " Əvvəl: {$before}." }} Səbəb: {{ $last->reason }}</span>@endif
