@extends('layout')
@section('title', $gap->name())
@section('content')
@php($user = auth()->user())
@php($costs = $user->seesCosts())
@php($more = $gap->more())
@php($last = $gap->isChanged() ? null : $gap->last())
@php($units = $gap->units())
@php($decides = $edits && $gap->decisions())
@php($found = $gap->isFromVisit())
<p class="crumb"><a href="{{ route('check', $project->id) }}">Cizgi ilə yoxlama</a></p>
<div class="head"><div><span class="code">{{ $gap->code() }}</span><h1>{{ $gap->name() }}</h1><p class="hint">{{ $gap::KINDS[$gap->kind] }}. {{ $gap->site()->name }}</p></div>@include('partials.status', ['status' => $gap->state(), 'names' => $gap::STATES])</div>
@if ($gap->isChanged() && $gap->isOpen())<p class="note warning">Son qərardan sonra cizgi və ya smeta dəyişib. Yeni rəqəmlərə baxın və qərarı yenidən yazın.</p>@endif
<dl class="sums small"><div><dt>Smetada</dt><dd>@if ($gap->inEstimate() === null)yoxdur @else{{ qty($gap->inEstimate()) }} {{ $gap->unit() }}@endif</dd></div>
<div><dt>{{ $found ? 'Baxışda' : 'Cizgidə' }}</dt><dd>@if ($gap->drawn === null)məlum deyil @else{{ qty($gap->drawn) }} {{ $gap->unit() }}@endif</dd></div>
@if ($gap->kind === 'quantity')<div><dt>Fərq</dt><dd>{{ $more->isPositive() ? '+' : '' }}{{ qty($more) }} {{ $gap->unit() }}</dd></div>
@php($sale = $gap->sale())<div><dt>Satış qiyməti ilə</dt><dd>@if ($sale === null)məlum deyil @else{{ $sale->isPositive() ? '+' : '' }}{{ azn($sale) }} AZN @endif</dd></div>@endif
@if ($costs && $gap->isOutside() || $costs && $gap->kind === 'quantity')@php($cost = $gap->cost())<div><dt>Ehtimal olunan xərc</dt><dd>@if ($cost === null)məlum deyil @else{{ $gap->kind === 'quantity' && $cost->isPositive() ? '+' : '' }}{{ azn($cost) }} AZN @endif</dd></div>@endif</dl>
@if ($gap->kind === 'part')<p class="note"><span class="code">{{ $gap->line->code() }}</span> {{ $gap->line->name }} işinin tərkibindədir: onun qiymətinə daxildir, ikinci dəfə xərc yazılmır.</p>@endif

<section><h2>Haradan götürülüb</h2>
<table class="grid"><thead><tr><th>Sənəd</th><th>{{ $found ? 'Harada' : 'Vərəq və ya kod' }}</th><th class="n">{{ $found ? 'Həcmi' : 'Cizgidə' }}</th>@if ($edits)<th></th>@endif</tr></thead><tbody>
@foreach ($gap->sources as $line)<tr><td class="what"><strong><a href="{{ $line->drawing->url() }}">{{ $line->drawing->title() }}</a></strong>@if (App\Support\Text::plain($line->name) !== App\Support\Text::plain($gap->name()))<span class="hint">Orada adı: {{ $line->name }}</span>@endif</td><td>{{ $line->place }}</td>
<td class="n" data-l="{{ $found ? 'Həcmi' : 'Cizgidə' }}">@if ($line->quantity === null)<span class="unknown">{{ $found ? 'məlum deyil' : 'oxunmur' }}</span>@else{{ qty($line->quantity) }} {{ $line->unit }}@endif</td>
@if ($edits)<td><a class="btn quiet" href="{{ route('drawings.line.edit', [$line->drawing_id, $line->id]) }}" aria-label="{{ $line->source() }}: dəyiş">Dəyiş</a></td>@endif</tr>@endforeach</tbody></table>
@if ($gap->sources->contains(fn ($line) => $line->quantity === null))<p class="hint">Həcmi öyrənəndə “Dəyiş” düyməsi ilə yazın. O vaxta qədər sual açıq qalır.</p>@endif</section>

@if ($units)<section id="vahid"><h2>Ölçü vahidi</h2>
@if ($gap->kind === 'unit')<p>Cizgidə və smetada vahid fərqlidir. Neçə {{ $gap->unit() }} olduğunu təsdiqləyənə qədər həcmlər müqayisə olunmur.</p>
@else<p>Təsdiqlənib: @foreach ($units as [$unit, $per, $factor]){{ $factor === null ? '?' : qty($per) }} {{ $unit }} = {{ $factor === null ? '?' : qty($factor) }} {{ $gap->unit() }}{{ $loop->last ? '.' : ', ' }}@endforeach</p>@endif
@if ($edits)@if ($gap->kind !== 'unit')<details class="more" @if ($errors->has('lines.*')) open @endif><summary class="btn quiet">Vahidi düzəlt</summary>@endif
<form class="narrow left" style="margin-bottom:0" method="post" action="{{ route('gaps.convert', [$project->id, $gap->ref]) }}">@csrf @include('partials.mark', ['version' => $gap->mark()])
@foreach ($units as $index => [$unit, $per, $factor])<div class="equal">@include('partials.cell', ['key' => "lines.{$index}.per", 'label' => "Cizgidə, {$unit}", 'value' => box($per ?? 1)])<b>=</b>@include('partials.cell', ['key' => "lines.{$index}.factor", 'label' => "Smetada, {$gap->unit()}", 'value' => box($factor)])</div>@endforeach
<p class="hint">Məsələn, bir boru 6 metrdirsə: 6 m = 1 ədəd.</p>
<button class="btn {{ $gap->kind === 'unit' ? '' : 'quiet' }}">Vahidi təsdiqlə</button></form>@if ($gap->kind !== 'unit')</details>@endif @endif</section>@endif

@if ($edits && $gap->isOutside())<section><h2>Bu, smetada varmı?</h2><p>{{ match (true) { $gap->kind === 'part' => 'Başqa işə aiddirsə, onu seçin.', $found => 'Smetadakı bir işin qiymətinə artıq daxildirsə, həmin işi göstərin.', default => 'Smetada başqa adla yazılıbsa və ya başqa işin tərkibindədirsə, onu göstərin.' } }}</p>
@if ($namesakes->isNotEmpty())<p>Smetada eyni adlı mövqe var:</p>@foreach ($namesakes as $line)<a class="row" href="{{ route('gaps.link', [$project->id, $gap->ref, 'movqe' => $line->ref()]) }}"><strong><span class="code">{{ $line->code() }}</span> {{ $line->name }}</strong><span class="hint">{{ $line->hint() }}</span><b>{{ qty($line->plan()) }} {{ $line->unit }}</b></a>@endforeach
@endif<p><a class="btn quiet" href="{{ route('gaps.link', [$project->id, $gap->ref]) }}">Smetada tap</a></p></section>@endif

@if ($asks)<section><h2>Material sifarişi</h2>
@if ($isAsked)<p>Bu material artıq sifarişə yazılıb: <span class="code">{{ $item->code() }}</span> {{ $item->name }}, {{ $item->unit }}.{{ $isOther ? ' Orada ölçü vahidi başqadır: yeni sifariş yazmazdan əvvəl onu dəqiqləşdirin.' : '' }}</p>@endif
@if ($need?->covered()->isPositive())<p>{{ $isTogether ? 'Smeta ilə birlikdə' : 'Cizgiyə görə' }} cəmi {{ qty($need->total() ?? $gap->lacking()) }} {{ $gap->unit() }} lazımdır, {{ qty($need->covered()) }} {{ $gap->unit() }} artıq sifariş olunub və ya alınıb.</p>
@elseif (! $isAsked)<p>Cizgiyə görə çatmayan {{ qty($left) }} {{ $gap->unit() }} üçün sifariş yaza bilərsiniz.</p>@endif
@if ($left->isPositive())<p><a class="btn {{ $isAsked ? 'quiet' : '' }}" href="{{ route('requests.create', [$project->id, 'ferq' => $gap->ref, ...$item ? ['movqe' => $item->ref()] : ['elave' => 1]]) }}">{{ $isAsked ? 'Yenə sifariş et' : 'Material sifariş et' }}</a></p>@endif</section>@endif

@include('changes.way', ['text' => 'Bu iş müqavilədə yoxdur. Sifarişçinin razılığını almaq üçün dəyişiklik sorğusu açın.'])

@if ($decides)<section id="qerar-yaz"><h2>{{ $last ? 'Qərarı dəyiş' : 'Qərar' }}</h2>
@if (array_keys($gap->decisions()) === [App\Models\Difference::OPEN])<p>Həcm məlum olana qədər yekun qərar yazılmır. Kimin və hansı tarixə qədər dəqiqləşdirəcəyini yazın.</p>@endif
<form class="narrow left" style="margin-bottom:0" method="post">@csrf @include('partials.mark', ['version' => $gap->mark()])
@include('partials.input', ['name' => 'decision', 'label' => 'Qərar', 'value' => $last?->decision, 'options' => count($gap->decisions()) > 1 ? ['' => 'Seçin'] + $gap->decisions() : $gap->decisions()])
@include('partials.input', ['name' => 'responsible_id', 'label' => 'Məsul şəxs', 'value' => $last?->responsible_id ?? $user->id, 'options' => ['' => 'Seçin'] + $people->mapWithKeys(fn ($person) => [$person->id => "{$person->full_name}, {$person->roleNames()}"])->all()])
@include('partials.input', ['name' => 'due_on', 'label' => 'Son tarix', 'type' => 'date', 'optional' => true, 'value' => $last?->due_on?->format('Y-m-d'), 'hint' => 'Dəqiqləşmə gözlənilirsə, mütləq yazın.'])
@if ($costs && $gap->kind !== 'part')@include('partials.input', ['name' => 'cost', 'label' => 'Ehtimal olunan xərc, AZN', 'optional' => true, 'value' => box($last?->cost), 'extra' => ['inputmode' => 'decimal', 'autocomplete' => 'off'], 'hint' => $gap->countedCost() === null ? 'Bilmirsinizsə, boş saxlayın: “məlum deyil” göstəriləcək.' : 'Boş saxlasanız, smetanın alış və işçilik qiyməti ilə hesablanan qalır: '.azn($gap->countedCost()).' AZN.'])@endif
@include('partials.input', ['name' => 'comment', 'label' => 'Şərh və ya sübut', 'textRows' => 3, 'optional' => true, 'value' => $last?->comment, 'extra' => ['maxlength' => 1000, 'placeholder' => 'Məsələn: sifarişçi 12.01 tarixli məktubla təsdiqləyib']])
<button class="btn {{ $gap->kind === 'unit' || $asks && ! $isAsked && $left->isPositive() ? 'quiet' : '' }}">{{ $last ? 'Yeni qərarı saxla' : 'Qərarı saxla' }}</button></form></section>@endif

@if ($gap->history->isNotEmpty())<section><h2>Qərarların tarixçəsi</h2>
@foreach ($gap->history as $row)<div class="row"><strong>{{ App\Models\Difference::DECISIONS[$row->decision] }}</strong><span class="hint">{{ $row->decided_at->format('d.m.Y H:i') }}, {{ $row->decider->full_name }}<br>{{ $gap::KINDS[$row->kind] }}. Smetada: {{ $row->planned === null ? 'yoxdur' : qty($row->planned)." {$row->unit}" }}, {{ $found ? 'baxışda' : 'cizgidə' }}: {{ $row->drawn === null ? 'məlum deyil' : qty($row->drawn)." {$row->unit}" }}<br>{{ $row->source }}
@if ($row->comment)<br>{{ $row->comment }}@endif</span><span class="hint">Məsul: {{ $row->responsible->full_name }}@if ($row->due_on)<br>Son tarix: {{ $row->due_on->format('d.m.Y') }}@endif @if ($costs && $row->cost !== null)<br>Xərc: {{ azn($row->cost) }} AZN @endif</span></div>@endforeach</section>@endif
@endsection
