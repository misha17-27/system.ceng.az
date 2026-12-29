{{-- What was accrued by these terms, the newest first. --}}
@if ($accruals->isNotEmpty() || $accruals->currentPage() > 1)<section id="hesablamalar"><h2>Hesablamalar</h2>@include('partials.said', ['at' => 'hesablamalar'])
<table class="grid"><thead><tr><th>Nə üçün</th><th>Vəziyyət</th>@if ($deal->kind !== 'fixed')<th class="n">{{ $deal->kind === 'volume' ? 'Həcm' : 'Gün' }}</th>@endif @if ($sees)<th class="n">Məbləğ</th>@endif</tr></thead><tbody>
@foreach ($accruals as $accrual)<tr><td class="what"><strong>@if (Route::has('accruals.show'))<a href="{{ route('accruals.show', $accrual->id) }}">{{ $accrual->about() }}</a>@else{{ $accrual->about() }}@endif</strong><span class="hint">{{ $accrual->title() }}, {{ $accrual->user->full_name }}</span>@if ($accrual->cancel_reason)<span class="hint">Səbəb: {{ $accrual->cancel_reason }}</span>@endif</td>
<td data-l="Vəziyyət">@include('partials.status', ['status' => $accrual->status, 'names' => $accrual::STATUSES])</td>
@if ($deal->kind !== 'fixed')<td class="n" data-l="{{ $deal->kind === 'volume' ? 'Həcm' : 'Gün' }}">{{ $accrual->quantity === null ? '' : qty($accrual->quantity) }}@if ($deal->unit) {{ $deal->unit }}@endif</td>@endif
@if ($sees)<td class="n" data-l="Məbləğ">@if ($accrual->amount === null)<span class="unknown">{{ $accrual::UNPRICED }}</span>@else{{ azn($accrual->amount) }}@endif</td>@endif</tr>@endforeach</tbody></table>
@include('partials.pages', ['list' => $accruals])</section>@endif
