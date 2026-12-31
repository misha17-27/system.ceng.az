{{-- The same line of the estimate is in the invoice of a supplier with its installation: is that the work he is paid for? --}}
@php($met = App\Support\Labour\Mounting::of($deal, $wages))
{{-- One main button on the page: a price that nobody has written comes first, then the oldest question. --}}
@php($next = $user->editsPrices() && $deal->rates->isEmpty() ? null : $met->first(fn (object $one) => ! $one->answer))
@if ($met->isNotEmpty())<section id="montaj"><h2>Təchizatçının montajı</h2>@include('partials.said', ['at' => 'montaj'])
@foreach ($met as $one)@php([$invoice, $said, $bag] = [$one->row->invoice, $one->answer, $errors->getBag("montaj-{$one->row->id}")])
<div class="choice {{ $said ? 'chosen' : '' }}" id="montaj-{{ $one->row->id }}"><p>Bu işin montajı təchizatçının invoysunda da var: @if ($user->seesMoney())<a href="{{ route('invoices.show', $invoice->id) }}">{{ $invoice->title() }}</a>@else{{ $invoice->title() }}@endif, {{ $invoice->supplier->name }}, {{ $invoice->dated_on->format('d.m.Y') }}.
Quraşdırılıb: {{ $one->volume->isPositive() ? qty($one->volume).' '.$deal->line->unit : 'həcm yazılmayıb' }}@if ($sees && $one->amount !== null), {{ azn($one->amount) }} AZN @if ($one->back->isPositive())<br><span class="hint">Qaytarılan malla birlikdə çıxılıb: {{ azn($one->back) }} AZN</span>@endif @endif</p>
@if ($one->amount === null)<p class="note warning">Montajın məbləği invoysda ayrılmayıb.@if ($sees && ! in_array($said?->answer, ['shared', 'other'], true)) Məbləğ və ya eyni iş olmadığı yazılana qədər ustaya hesablanan haqq maya dəyərinə və borca daxil deyil.@endif @if ($open && $user->editsMoney())<a href="{{ route('invoices.split', [$invoice->id, $one->row->id]) }}">Paketi böl</a>@elseif ($open) Məbləği maliyyə əməkdaşı yazır.@endif</p>@endif
@if ($said?->answer === 'shared' && $one->volume->isZero())<p class="note warning">Təchizatçının nə qədər quraşdırdığı yazılmayıb, ona görə ustanın həcmindən heç nə çıxılmır.@if ($open && $user->editsMoney() && $one->amount !== null) <a href="{{ route('invoices.split', [$invoice->id, $one->row->id]) }}">Həcmi yaz</a>@endif</p>@endif
@if ($said)<p><strong>{{ $said::QUESTION }}</strong> {{ $said::ANSWERS[$said->answer] }}<br><span class="hint">{{ $said->user->full_name }}, {{ $said->created_at->format('d.m.Y') }}</span></p>@endif
@if ($open && $user->approvesReports())@if ($said)<details class="more" @if ($bag->any()) open @endif><summary class="btn quiet">Cavabı dəyiş</summary>@endif
<form method="post" action="{{ route('deals.montage', [$deal->id, $one->row->id]) }}">@csrf<input type="hidden" name="version" value="{{ $one->version }}">
<fieldset class="field @if ($bag->any()) bad @endif"><legend>{{ App\Models\MontageAnswer::QUESTION }}</legend>
@foreach (App\Models\MontageAnswer::ANSWERS as $key => $answer)<label class="check"><input type="radio" name="answer" value="{{ $key }}" @checked($said?->answer === $key)> <span>{{ $answer }}<br><span class="hint">{{ App\Models\MontageAnswer::MEANINGS[$key] }}</span></span></label>@endforeach
@if ($bag->any())<p class="wrong" role="alert">{{ $bag->first() }}</p>@endif</fieldset>
<button class="btn {{ $one === $next ? '' : 'quiet' }}">Cavabı yaz</button></form>@if ($said)</details>@endif
@elseif ($open && ! $said)<p class="hint">Eyni iş olub-olmadığını layihə rəhbəri yazır.@if ($one->amount !== null) O vaxta qədər ikisi də sayılır.@endif</p>@endif</div>
@endforeach</section>@endif
