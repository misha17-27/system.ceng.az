@extends('layout')
@section('title', $transfer->title())
@section('content')
<p class="crumb"><a href="{{ route('transfers', $project->id) }}">Binalar arası köçürmə</a></p>
<div class="head"><div><h1>{{ $transfer->title() }}</h1><p class="hint"><a href="{{ route('projects.show', $project->id) }}">{{ $project->title() }}</a></p></div>@include('partials.status', ['status' => $transfer->status, 'names' => $transfer::names($project)])</div>
@if ($transfer->status === 'refused')<p class="note warning">Rədd edilib, material yerində qalıb. Səbəb: {{ $transfer->decide_reason }}</p>
@elseif ($transfer->status === 'cancelled')<p class="note warning">Ləğv edilib, material əvvəlki yerinə qayıdıb. Səbəb: {{ $transfer->cancel_reason }}</p>
@elseif ($transfer->status === 'withdrawn')<p class="note">Geri götürülüb, material yerində qalıb.</p>
@elseif ($transfer->isWaiting() && $project->isClosed())<p class="note">Layihə bağlanıb, bu köçürmə təsdiqlənməyib. Material yerindədir.</p>
@elseif ($transfer->isWaiting() && ! $decides)<p class="note">Layihə rəhbərinin qərarı gözlənilir. Material hələ yerindədir.</p>@endif
<dl class="facts"><div><dt>Material</dt><dd>{{ $item->name }}</dd></div><div><dt>Miqdar</dt><dd>{{ $transfer->amount() }}@if ($transfer->owner === 'customer')<span class="hint consent">sifarişçinin materialı</span>@endif</dd></div>
@include('transfers.ends', ['linked' => true, 'over' => ! in_array($transfer->status, $transfer::ALIVE, true)])
<div><dt>Tarix</dt><dd>{{ $transfer->happened_on->format('d.m.Y') }}</dd></div><div><dt>Səbəb</dt><dd class="lines">{{ $transfer->reason }}</dd></div>
<div><dt>Yazdı</dt><dd class="lines">{{ $transfer->user->full_name }}, {{ $transfer->created_at->format('d.m.Y') }}</dd></div>
@if ($transfer->decider && ($transfer->decided_by !== $transfer->user_id || $transfer->status === 'refused'))<div><dt>{{ $transfer->status === 'refused' ? 'Rədd etdi' : 'Təsdiqlədi' }}</dt><dd class="lines">{{ $transfer->decider->full_name }}, {{ $transfer->decided_at->format('d.m.Y') }}</dd></div>@endif
@if ($transfer->canceller)<div><dt>Ləğv etdi</dt><dd class="lines">{{ $transfer->canceller->full_name }}, {{ $transfer->cancelled_at->format('d.m.Y') }}</dd></div>@endif
@if ($here)@include('transfers.here', $here)@endif</dl>
@if ($here)@error('quantity')<p class="note error" role="alert" tabindex="-1" autofocus>{{ $message }}</p>@enderror
<form class="narrow left" style="margin-bottom:12px" method="post" action="{{ route('transfers.confirm', $transfer->id) }}">@csrf @if ($products)@include('transfers.products')@endif<button class="btn wide">Təsdiqlə və köçür</button></form>@endif
@if ($decides && in_array($transfer->status, $transfer::ALIVE, true) || $withdraws)<div class="actions">@if ($here)@include('partials.danger', ['bag' => 'imtina', 'action' => route('transfers.refuse', $transfer->id), 'text' => 'Rədd et', 'question' => 'Material yerində qalacaq. Səbəbi köçürməni yazan əməkdaş görəcək.', 'yes' => 'Bəli, rədd et'])
@elseif ($decides && $transfer->status === 'confirmed')@include('partials.danger', ['bag' => 'legv', 'action' => route('transfers.cancel', $transfer->id), 'text' => 'Köçürməni ləğv et', 'question' => 'Bütün miqdar əvvəlki yerinə qayıdacaq. Bu, material yeni yerdə anbarda olduğu müddətdə mümkündür.', 'yes' => 'Bəli, ləğv et'])@endif
@if ($withdraws)@include('partials.danger', ['bag' => 'geri', 'action' => route('transfers.withdraw', $transfer->id), 'text' => 'Geri götür', 'question' => 'Köçürmə artıq lazım deyil? Material yerində qalacaq.', 'yes' => 'Bəli, geri götür', 'noReason' => true])@endif</div>@endif
@endsection
