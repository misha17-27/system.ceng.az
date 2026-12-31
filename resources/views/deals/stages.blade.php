{{-- The parts of a whole sum. Each is accrued once, when it is finished. "done" has the accruals by stage. --}}
<section id="merheleler"><h2>Mərhələlər</h2>@include('partials.said', ['at' => 'merheleler'])
@php($marks = $open && $user->marksWorkers() && ! $deal->starts_on->isFuture())
@if ($marks && $deal->stages->contains(fn ($stage) => ! $done->has($stage->id)))<p class="hint">Mərhələ bitəndə yanındakı “Bitib” düyməsini basın.</p>@endif
@foreach ($deal->stages as $stage)@php($accrual = $done->get($stage->id))<div class="row"><strong>{{ $stage->name }}</strong><span class="hint">@if ($sees)@if ($stage->amount === null)<span class="unknown">məbləğ yazılmayıb</span>@else{{ azn($stage->amount) }} AZN @endif @endif
@if ($accrual)@include('partials.status', ['status' => $accrual->status, 'names' => $accrual::STATUSES])@else<span class="tag">Bitməyib</span>@endif</span>
@if ($accrual)<a href="{{ route('accruals.show', $accrual->id) }}">{{ $accrual->title() }}</a>
@elseif ($marks)<form method="post" action="{{ route('deals.stage', [$deal->id, $stage->id]) }}">@csrf <input type="hidden" name="form_key" value="{{ Str::uuid() }}"><button class="btn quiet">Bitib</button></form>@endif</div>
@endforeach</section>
