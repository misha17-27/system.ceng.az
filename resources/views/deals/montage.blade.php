{{-- The same line of the estimate is in the invoice of a supplier with its installation: is that the work he is paid for? --}}
@php($met = App\Support\Labour\Mounting::of($deal, $wages))
@if ($met->isNotEmpty())<section id="montaj"><h2>Təchizatçının montajı</h2>@include('partials.said', ['at' => 'montaj'])
@foreach ($met as $one)@php([$invoice, $bag] = [$one->row->invoice, $errors->getBag("montaj-{$one->row->id}")])
<div class="choice {{ $one->answer ? 'chosen' : '' }}" id="montaj-{{ $one->row->id }}"><p>Bu işin montajı təchizatçının invoysunda da var: @if ($user->seesMoney())<a href="{{ route('invoices.show', $invoice->id) }}">{{ $invoice->title() }}</a>@else{{ $invoice->title() }}@endif, {{ $invoice->supplier->name }}, {{ $invoice->dated_on->format('d.m.Y') }}.
Quraşdırılıb: {{ $one->volume->isPositive() ? qty($one->volume).' '.$deal->line->unit : 'həcm yazılmayıb' }}@if ($sees && $one->amount !== null), {{ azn($one->amount) }} AZN @endif</p>
@if ($one->amount === null)<p class="note warning">Montajın məbləği invoysda ayrılmayıb.@if (! in_array($one->answer?->answer, ['shared', 'other'], true)) O yazılana qədər ustaya hesablanan haqq maya dəyərinə və borca daxil deyil.@endif @if ($open && $user->editsMoney())<a href="{{ route('invoices.split', [$invoice->id, $one->row->id]) }}">Paketi böl</a>@else Onu maliyyəçi yazır.@endif</p>@endif
@if ($one->answer)<p><strong>Eyni işdir?</strong> {{ $one->answer::ANSWERS[$one->answer->answer] }} <span class="hint">{{ $one->answer->user->full_name }}, {{ $one->answer->created_at->format('d.m.Y') }}</span></p>@endif
@if ($open && $user->approvesReports())@if ($one->answer)<details class="more" @if ($bag->any()) open @endif><summary class="btn quiet">Cavabı dəyiş</summary>@endif
<form method="post" action="{{ route('deals.montage', [$deal->id, $one->row->id]) }}">@csrf<input type="hidden" name="version" value="{{ $one->version }}">
<fieldset class="field @if ($bag->any()) bad @endif"><legend>{{ App\Models\MontageAnswer::QUESTION }}</legend>
@foreach (App\Models\MontageAnswer::ANSWERS as $key => $answer)<label class="check"><input type="radio" name="answer" value="{{ $key }}" @checked($one->answer?->answer === $key)> <span>{{ $answer }} <span class="hint">{{ App\Models\MontageAnswer::MEANINGS[$key] }}</span></span></label>@endforeach
@if ($bag->any())<p class="wrong" role="alert">{{ $bag->first() }}</p>@endif</fieldset>
<button class="btn {{ $one->answer ? 'quiet' : '' }}">Cavabı yaz</button></form>@if ($one->answer)</details>@endif
@elseif (! $one->answer)<p class="hint">Eyni iş olub-olmadığını layihə rəhbəri yazır. O vaxta qədər ikisi də sayılır.</p>@endif</div>
@endforeach</section>@endif
