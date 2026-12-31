{{-- The parts of a whole sum. Each is accrued once, when it is finished. "done" has the accruals by stage. --}}
<section id="merheleler"><h2>Mərhələlər</h2>@include('partials.said', ['at' => 'merheleler'])
@foreach ($deal->stages as $stage)@php($accrual = $done->get($stage->id))<div class="row"><strong>{{ $stage->name }}</strong><span class="hint">@if ($sees)@if ($stage->amount === null)<span class="unknown">məbləğ yazılmayıb</span>@else{{ azn($stage->amount) }} AZN @endif @endif</span>
@if ($accrual)@include('partials.status', ['status' => $accrual->status, 'names' => $accrual::STATUSES])@else<span class="tag">Bitməyib</span>@endif</div>
@endforeach</section>
