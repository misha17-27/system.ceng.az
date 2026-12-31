@extends('layout')
@section('title', 'Gözlənilən nəticə')
@section('content')
<p class="crumb"><a href="{{ route('projects.show', $project->id) }}">{{ $project->title() }}</a></p>
<h1>Gözlənilən nəticə</h1>
@if ($found === null)<p class="empty">Nəticə məlum deyil: heç bir mövqenin alış və ya işçilik qiyməti yazılmayıb. Smetada qiymətləri yazın.</p>@else
@php($to = fn (string $what) => route('projects.result', [$project->id, 'hisse' => $what]).'#movqeler')
@php($parts = [
    ['+', $found->isSigned ? 'Müqavilə, indiki məbləğ' : 'Smetaların satışı (müqavilə yoxdur)', $found->contract, $found->isSigned ? (auth()->user()->seesSettlements() ? route('summary.customers', ['layihe' => $project->id]) : null) : route('projects.show', $project->id).'#smetalar'],
    ['−', 'Faktiki maya dəyəri', $found->cost, route('summary.costs', ['layihe' => $project->id, 'dovr' => 'butun']), $money->isPart()],
    ['−', 'Qalan material', $found->hand, auth()->user()->seesStock() ? route('stock', $project->id) : null],
    ['−', 'Alınmalı material', $found->purchase, $to('purchase')], ['−', 'Görülməli iş', $found->work, $to('work')], ['−', 'Görülüb, hələ hesablanmayıb', $found->owing, $to('owing')],
    ['−', "Qiyməti yazılmamış mövqelər: {$found->unknown}", $found->out, $to('unknown')],
])
<table class="grid"><tbody>
@foreach ($parts as $one)@php([$sign, $name, $sum, $url] = $one)@continue($sum->isZero() && $loop->index > 1)<tr><td class="what">@if ($url)<a href="{{ $url }}">{{ $name }}</a>@else{{ $name }}@endif @if ($one[4] ?? false)<span class="partial">natamam</span>@endif</td><td class="n">{{ $sign === '−' && ! $sum->isZero() ? '−' : '' }}{{ azn($sum) }}</td></tr>@endforeach
<tr class="sub"><td class="what"><strong>Gözlənilən nəticə</strong>@if ($found->isPart) <span class="partial">natamam</span>@endif</td><td class="n"><strong>{{ azn($found->result) }}</strong></td></tr></tbody></table>
@if ($found->isPart && ($reasons = $money->reasons(auth()->user(), withStock: true)))@include('projects.reasons')@endif
@if ($found->unknown)<p class="note warning">Natamam: {{ $found->unknown }} mövqe, satış {{ azn($found->unknownSale) }} AZN. Qiyməti yazılana qədər bu mövqelərdən qazanc gözlənilmir.</p>@endif
@if ($waiting && ! $waiting->sum->isZero())<p class="hint">Gözləyən dəyişikliklər: təsdiqlənsə {{ $waiting->sum->isPositive() ? '+' : '' }}{{ azn($waiting->sum) }} AZN. Bu məbləğ nəticəyə daxil deyil. @can('see-changes')<a href="{{ route('changes', $project->id) }}">Dəyişikliklərə bax</a>@endcan</p>@endif
@if ($found->isSigned && ($other = $project->estimates->where('vat', '!=', $project->contract->vat))->isNotEmpty())<p class="note warning">Müqavilənin məbləği {{ $project->contract->vat }}, {{ $other->map(fn ($estimate) => "{$estimate->number} smetasının qiymətləri isə {$estimate->vat}")->implode(', ') }} yazılıb. Ona görə nəticə düzgün olmaya bilər.</p>@endif
@if ($rows)<section id="movqeler"><h2>{{ ['purchase' => 'Alınmalı material', 'work' => 'Görülməli iş', 'owing' => 'Görülüb, hələ hesablanmayıb', 'unknown' => 'Qiyməti yazılmamış mövqelər'][$part] }}</h2>
@foreach ($rows as $row)@php($line = $lines[$row->id])<div class="row"><strong><span class="code">{{ $line->code() }}</span> {{ $line->name }}</strong><span class="hint">{{ $part === 'purchase' ? 'çatmır: '.qty($row->lack) : ($part === 'work' ? 'qalıb: '.qty($row->todo) : 'görülüb: '.qty($row->done)) }} {{ $line->unit }}</span><b>{{ azn($row->amount) }}</b></div>@endforeach
@if ($part === 'owing' && $found->loose->isPositive())<div class="row"><strong><a href="{{ route('summary.costs', ['layihe' => $project->id, 'dovr' => 'butun', 'movqesiz' => 'bolunmeyib']) }}">Bölünməyib</a></strong><span class="hint">Bu ödənişlərin hansı işə aid olduğu yazılmayıb. Onlar yuxarıdakı işlərin haqqı ola bilər, ona görə çıxılır.</span><b>−{{ azn($found->loose) }}</b></div>@endif
@if ($rows->isEmpty() && ! ($part === 'owing' && $found->loose->isPositive()))<p class="empty">Burada mövqe yoxdur.</p>@endif
@include('partials.pages', ['list' => $rows, 'back' => 'Əvvəlki səhifə', 'next' => 'Növbəti səhifə'])</section>@endif @endif
@endsection
