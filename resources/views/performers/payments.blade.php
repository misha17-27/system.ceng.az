<section id="odenisler"><div class="head"><h2>Ödənişlər</h2>@if (auth()->user()->editsMoney() && $projects->isNotEmpty())<a class="btn" href="{{ route('payments.create', ['usta' => $performer->id]) }}">Ödəniş yaz</a>@endif</div>
<form class="filter dates" method="get" action="{{ route('performers.show', $performer->id) }}#odenisler">
@include('partials.input', ['name' => 'bas', 'label' => 'Hansı tarixdən', 'type' => 'date', 'value' => $period['bas']])
@include('partials.input', ['name' => 'son', 'label' => 'Hansı tarixə qədər', 'type' => 'date', 'value' => $period['son']])
<button class="btn quiet">Göstər</button></form>
@if ($payments?->isEmpty())<p class="empty">{{ $last ? "Bu dövrdə ona ödəniş yazılmayıb. Son ödəniş: {$last->format('d.m.Y')}" : 'Ona hələ ödəniş yazılmayıb.' }}</p>
@elseif ($payments)<p>Bu dövrdə ödənilib: <strong>{{ azn($paid) }} AZN</strong></p>
<div>@foreach ($payments as $payment)@can('see-money')<a class="row" href="{{ route('payments.show', $payment->id) }}">@else<div class="row">@endcan<strong>{{ $payment->purposeName() }}, {{ $payment->project->title() }}</strong><span class="hint">{{ $payment->happened_on->format('d.m.Y') }}, {{ $payment->title() }}</span>@if ($payment->reversal)<span class="tag loss">Geri alınıb</span>@else<b>{{ azn($payment->amount) }} AZN</b>@endif @can('see-money')</a>@else</div>@endcan
@endforeach</div>@include('partials.pages', ['list' => $payments])@endif</section>
