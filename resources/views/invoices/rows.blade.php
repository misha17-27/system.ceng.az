@forelse ($invoices as $row)@php($invoice = $row['invoice'])
<a class="row" href="{{ route('invoices.show', $invoice->id) }}"><strong>{{ $invoice->title() }}, {{ $invoice->supplier->name }}</strong><span class="hint">{{ collect([
  $invoice->dated_on->format('d.m.Y'), $row['projects'],
  $invoice->due_on && $row['left']->isPositive() ? 'son ödəniş: '.$invoice->due_on->format('d.m.Y') : null,
  auth()->user()->seesOrderPrices() && $invoice->status === 'posted' ? 'məbləğ: '.azn($row['amount']).' AZN' : null,
  auth()->user()->seesOrderPrices() && $row['left']->isPositive() ? 'qalıb: '.azn($row['left']).' AZN' : null,
])->filter()->implode(', ') }}</span>@include('partials.status', ['status' => $row['state'], 'names' => $invoice::STATUSES])</a>
@empty<p class="empty">{{ $empty }}</p>@endforelse
