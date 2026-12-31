@forelse ($payments as $payment)@php($parts = $payment->allocations->whereIn('project_id', $mine))
<a class="row" href="{{ route('payments.show', $payment->id) }}"><strong>{{ $payment->title() }}, {{ $payment->supplier?->name ?? $payment->performer?->name ?? $parts->first()->expense->payee }}</strong><span class="hint">{{ collect([
  $payment->happened_on->format('d.m.Y'), $parts->map(fn ($part) => $part->project->title())->unique()->implode(', '),
  $parts->map(fn ($part) => match (true) { $part->invoice !== null => $part->invoice->title(), $part->expense !== null => $part->expense->category->name, $payment->performer !== null => $payment->purposeName(), default => 'avans' })->unique()->implode(', '),
])->filter()->implode(', ') }}</span>@if ($payment->reversal)<span class="tag loss">Geri alınıb</span>@elsecan('see-order-prices')<b>{{ azn(App\Support\Money\Debts::sum($parts->pluck('amount'))) }} AZN</b>@endif</a>
@empty<p class="empty">{{ $empty }}</p>@endforelse
