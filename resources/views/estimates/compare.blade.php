@extends('layout')
@section('title', 'Yeni versiyanın müqayisəsi')
@section('content')
<p class="crumb"><a href="{{ route('estimates.show', $estimate->id) }}">{{ $project->code }}, smeta {{ $estimate->number }}</a></p>
<h1>Yeni versiyanın müqayisəsi</h1>
@if (! $changes)<p class="hint">{{ $draft->filename }}</p>
@include('estimates.errors', ['problems' => $draft->data['errors'], 'again' => route('estimates.renew', $estimate->id)])
@else
@php($number = $draft->data['info']['number'])
@php($names = ['deyisen' => 'Dəyişən mövqelər', 'qiymet' => 'Müqavilə qiyməti qalan mövqelər', 'nomre' => 'Nömrəsi dəyişən mövqelər', 'yeni' => 'Yeni mövqelər', 'qayidan' => 'Qayıdan mövqelər', 'cixan' => 'Çıxarılan mövqelər'])
@php($empty = $changes->isEmpty())
@php($more = $after->sale->minus($before->sale))
@php($known = fn ($sum, int $unknown, int $all) => $all && $unknown === $all ? null : azn($sum))
@php([$old, $new] = [$known($before->sale, $before->unpriced, $before->count), $known($after->sale, $after->unpriced, $after->count)])
<p class="hint">{{ $draft->filename }}, {{ count($changes->rows) }} mövqe. {{ $empty ? '' : 'Hələ heç nə saxlanılmayıb.' }}</p>
@if ($number !== '' && App\Support\Text::fold($number) !== App\Support\Text::fold($estimate->number))<p class="note warning">Faylda smetanın nömrəsi “{{ $number }}” yazılıb, siz isə {{ $estimate->number }} smetasını yeniləyirsiniz. Fayl düzgündür?</p>@endif
@if (! $changes->pairs())<p class="note warning">Hazırkı smetanın heç bir mövqeyi bu faylda tapılmadı. Fayl düzgündür?</p>@endif
@if ($problems)<div class="note error" role="alert"><strong>Bu fayl hələ saxlanıla bilməz.</strong><ul>@foreach (array_slice($problems, 0, 20) as $problem)<li>{{ $problem }}</li>@endforeach</ul>@if (count($problems) > 20)<p>Daha {{ count($problems) - 20 }} belə yer var.</p>@endif</div>@endif
@if ($empty)<p class="note">Bu fayl smetada heç nəyi dəyişmir, yeni versiya lazım deyil.</p>@endif
<dl class="sums small">@foreach (['deyisen' => 'Dəyişən', ...$counts['qiymet'] ? ['qiymet' => 'Qiyməti qalır'] : [], 'nomre' => 'Yeni nömrə', 'yeni' => 'Yeni', ...$counts['qayidan'] ? ['qayidan' => 'Qayıdan'] : [], 'cixan' => 'Çıxarılan'] as $list => $name)<div><dt>{{ $name }}</dt><dd>@if ($counts[$list])<a href="#{{ $list }}">{{ $counts[$list] }}</a>@else 0 @endif</dd></div>@endforeach
<div><dt>Dəyişmir</dt><dd>{{ count($changes->same()) }}</dd></div></dl>
<dl class="sums">@foreach (['Satış dəyəri, indi' => $old, 'Yeni versiyada' => $new, 'Fərq' => $old === null || $new === null ? null : ($more->isPositive() ? '+' : '').azn($more)] as $name => $value)<div><dt>{{ $name }}</dt><dd>@if ($value === null)<span class="unknown">məlum deyil</span>@else{{ $value }} AZN @endif</dd></div>@endforeach</dl>
<p class="hint">Plan maya dəyəri, AZN: {{ $known($before->cost, $before->incomplete, $before->count) ?? 'məlum deyil' }} → {{ $known($after->cost, $after->incomplete, $after->count) ?? 'məlum deyil' }}.</p>
@foreach (['Hazırkı smetada' => $before, 'Yeni versiyada' => $after] as $where => $total)
@if ($total->unpriced)<p class="hint">{{ $where }} {{ $total->unpriced }} mövqenin satış qiyməti hələ yoxdur, onlar satış dəyərinə daxil deyil.</p>@endif
@if ($total->incomplete)<p class="hint">{{ $where }} {{ $total->incomplete }} mövqenin alış və ya işçilik qiyməti məlum deyil, onlar maya dəyərinə daxil deyil.</p>@endif
@endforeach
@if ($changes->agreed)<p class="note">Müqavilə var: əvvəlki mövqelərin satış qiyməti və müqavilənin məbləği ({{ azn($project->contract->amount) }} AZN) dəyişmir.</p>
@elseif ($project->isTender() && $project->offers->isNotEmpty())<p class="note">Qiymət təklifində yazılmış satış qiymətləri olduğu kimi qalır.@if ($project->offers->first()->isApproved()) Təsdiqlənmiş versiya yeni smetaya uyğun olmayacaq, sifarişçiyə yenisini hazırlayın.@endif</p>@endif
@if ($sites = $changes->newSites())<p>Yeni binalar yaradılacaq: @foreach ($sites as $code => $name)<span class="code">{{ $code }}</span> {{ $name }}{{ $loop->last ? '' : ', ' }}@endforeach</p>@endif
@if ($doubtful = $changes->doubtful())<p class="note warning">{{ $doubtful }} yeni mövqe əvvəlkilərdən biri ola bilər. <a href="#yeni">Siyahıda yoxlayın</a>: əvvəlki mövqedirsə, onu seçin. Onda sifariş, qəbul və hesabatlar onunla qalacaq.</p>@endif
@if ($guesses = $changes->guesses())<p class="note warning">{{ $guesses }} mövqenin adı smetada təkrarlanır, sistem onları nömrəsinə və miqdarına görə tapıb. Aşağıdakı siyahılarda “Bu, əvvəlki hansı mövqedir?” xanalarını yoxlayın.</p>@endif
<form method="post" action="{{ route('estimates.compare', [$estimate->id, ...request()->only(array_keys($names))]) }}">@csrf<button class="first" name="action" value="link" tabindex="-1" aria-hidden="true">Seçimləri tətbiq et</button><input type="hidden" name="version" value="{{ $changes->mark() }}">
@if ($errors->has('links.*'))<p class="note error" role="alert">Qırmızı xanaları düzəldin.</p>@endif
@foreach ($names as $name => $title)@php($list = $lists[$name])
@if ($counts[$name])<section id="{{ $name }}"><h2>{{ $title }}: {{ $counts[$name] }}</h2>
@if ($name === 'cixan')<p class="hint">Bunlar yeni faylda yoxdur. Planda olmayacaq, amma onlar üzrə sifariş, qəbul və hesabatlar qalacaq.</p>
<table class="grid"><thead><tr><th>Kod</th><th>Ad</th><th class="n">Miqdar</th><th>Əməliyyatlar</th></tr></thead><tbody>
@foreach ($list as $line)@php($done = $changes->operations($line))<tr><td class="code">{{ $line->code() }}</td><td class="what"><strong>{{ $line->name }}</strong><span class="hint">{{ collect([$line->section, $line->spec])->filter()->implode(', ') }}</span></td><td class="n" data-l="Miqdar">{{ qty($line->quantity) }} {{ $line->unit }}</td><td data-l="Əməliyyatlar">@if ($done)<span class="tag preparing">{{ implode(', ', $done) }}</span>@else yoxdur @endif</td></tr>@endforeach</tbody></table>
@elseif ($name === 'yeni')<table class="grid"><thead><tr><th>Kod</th><th>Ad</th><th class="n">Miqdar</th><th class="n">Satış</th></tr></thead><tbody>
@foreach ($list as $index)@php($row = $changes->rows[$index])<tr><td class="code">{{ $changes->code($index) }}</td><td class="what"><strong>{{ $row['name'] }}</strong><span class="hint">{{ collect([$row['section'], $row['spec']])->filter()->implode(', ') }}</span>@include('estimates.former')</td><td class="n" data-l="Miqdar">{{ qty($row['quantity']) }} {{ $row['unit'] }}</td><td class="n" data-l="Satış">@if ($row['sale_price'] === null)<span class="unknown">yazılmayıb</span>@else{{ price($row['sale_price']) }}@endif</td></tr>@endforeach</tbody></table>
@else @if ($name === 'qiymet')<p class="hint">Faylda bunların yalnız satış qiyməti başqadır, o isə müqavilədəki kimi qalır.</p>@elseif ($name === 'qayidan')<p class="hint">Bunlar əvvəllər smetadan çıxarılmışdı, yeni faylda isə yenə var. Sifariş, qəbul və hesabatlar onlarla qalıb.</p>@endif @include('estimates.pairs')@endif
@include('partials.pages', ['list' => $list->fragment($name), 'back' => 'Əvvəlki səhifə', 'next' => 'Növbəti səhifə'])
@if ($name !== 'cixan' && collect($list->items())->contains(fn (int $index) => ! $changes->isCertain($index) && $changes->offers($index)->isNotEmpty()))<div class="actions" style="margin-top:14px"><button class="btn quiet" name="action" value="link">Seçimləri tətbiq et</button></div>@endif</section>@endif @endforeach
@if (! $empty && ! $problems)<section><h2>Yeni versiyanı saxla</h2><div class="narrow left" style="margin-bottom:0">
@include('partials.input', ['name' => 'dated_on', 'label' => 'Yeni smetanın tarixi', 'type' => 'date', 'value' => $draft->data['info']['dated_on'], 'optional' => true])
@include('partials.input', ['name' => 'note', 'label' => 'Nə dəyişib və niyə?', 'optional' => true, 'extra' => ['maxlength' => 300, 'placeholder' => 'Məsələn: sifarişçi damın sahəsini dəqiqləşdirib']])
<div class="actions"><button class="btn" name="action" value="save">Versiya {{ $estimate->version + 1 }} kimi saxla</button><a class="btn quiet" href="{{ route('estimates.renew', $estimate->id) }}">Başqa fayl</a></div></div></section>
@else<p style="margin-top:24px"><a class="btn" href="{{ route('estimates.renew', $estimate->id) }}">Başqa fayl yüklə</a></p>@endif</form>
@endif
@endsection
