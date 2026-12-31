@php([$user, $costs] = [auth()->user(), auth()->user()->seesCosts()])
{{-- Whoever may not know what masters earn sees no sum that has it in it either: it could be counted out of the others. --}}
@php([$isClosed, $parts] = [$money->isClosedTo($user), $money->partsFor($user)])
<dl class="sums"><div><dt>Alınıb, invoyslar üzrə</dt><dd>{{ azn($money->invoiced) }} AZN</dd></div>
@if ($costs && ! $isClosed)<div><dt>Faktiki maya dəyəri</dt><dd>@if ($money->cost() === null)<span class="unknown">məlum deyil</span>@else{{ azn($money->cost()) }} AZN @if ($money->isPart())<span class="partial">natamam</span>@endif @endif
@if ($money->wages->twice->isPositive())<br><a class="partial" href="{{ route('deals', $project->id) }}#ne-etmeli">Təkrar ola bilər: {{ azn($money->wages->twice) }} AZN</a>@endif</dd></div>
@elseif ($costs)<div><dt>İşlədilən material</dt><dd>@if ($money->used() === null)<span class="unknown">məlum deyil</span>@else{{ azn($money->used()) }} AZN @if ($money->usedUnknown())<span class="partial">natamam</span>@endif @endif</dd></div>@endif
@if ($costs)<div><dt>Qalan materialın dəyəri</dt><dd>@if ($money->stockValue() === null)<span class="unknown">məlum deyil</span>@else{{ azn($money->stockValue()) }} AZN @if ($money->stockUnknown())<span class="partial">natamam</span>@endif @endif</dd></div>@endif</dl>
@if ($costs && ! $isClosed)<p class="hint">Faktiki maya dəyəri: işlədilən material {{ $money->used() === null ? 'məlum deyil' : azn($money->used()).' AZN' }}, ustalar və texnika {{ azn($money->wages->accrued) }} AZN,@if ($money->wages->montage->isPositive()) invoyslardakı montaj {{ azn($money->wages->montage) }} AZN,@endif əlavə xərclər {{ azn($money->expenses) }} AZN. Alınan material, ödənişlər və borc başqa şeyi göstərir və bununla toplanmır.</p>@endif
@php([$unpriced, $reasons] = [$costs ? $money->unpriced() : [], $costs && ! $isClosed ? $money->undone() : collect()])
@if ($unpriced || $reasons->isNotEmpty())<div class="note warning" style="margin-bottom:16px">Natamam hesab, çünki:<ul>
@if ($unpriced)<li>Alış qiyməti məlum deyil: @foreach (App\Support\Supply\Items::many($project, array_slice($unpriced, 0, 5)) as $item)<a href="{{ route('stock.item', [$project->id, $item->ref()]) }}">{{ $item->name }} ({{ $item->code() }})</a>{{ $loop->last ? '' : '; ' }}@endforeach @if (count($unpriced) > 5) və <a href="{{ route('stock', $project->id) }}">daha {{ count($unpriced) - 5 }}</a>@endif. @if ($user->editsMoney() && ! $project->isClosed())<a href="{{ route('invoices.create') }}">İnvoysu yazın</a>, qiymət özü görünəcək.@else İnvoys yazılanda qiymət özü görünəcək.@endif</li>
@endif
@include('deals.reasons')</ul></div>@endif
@php([$total, $hasAdvance] = [fn (string $what) => App\Support\Money\Debts::sum(array_column($parts, $what)), array_filter($parts, fn (object $part) => $part->advance->isPositive()) !== []])
@php($lists = ['suppliers' => route('invoices', ['q' => $project->code]), 'performers' => route('deals', $project->id), 'expenses' => route('expenses', ['q' => $project->code])])
<table class="grid"><thead><tr><th>Kimə, AZN</th><th class="n">Ödənilib</th><th class="n">Borc</th>@if ($hasAdvance)<th class="n">Avans</th>@endif</tr></thead><tbody>
@foreach ($parts as $name => $part)<tr><td class="what"><strong><a href="{{ $lists[$name] }}">{{ $money::PARTS[$name] }}</a></strong></td><td class="n" data-l="Ödənilib">{{ azn($part->paid) }}</td><td class="n" data-l="Borc"><strong>{{ azn($part->debt) }}</strong></td>@if ($hasAdvance)<td class="n" data-l="Avans">{{ azn($part->advance) }}</td>@endif</tr>@endforeach
@unless ($isClosed)<tr><td class="what"><strong>Cəmi</strong></td><td class="n" data-l="Ödənilib">{{ azn($total('paid')) }}</td><td class="n" data-l="Borc"><strong>{{ azn($total('debt')) }}</strong></td>@if ($hasAdvance)<td class="n" data-l="Avans">{{ azn($total('advance')) }}</td>@endif</tr>@endunless</tbody></table>
@if ($isClosed)<p class="hint">Bəzi məbləğlər sizə bağlıdır, ona görə ümumi cəm göstərilmir.</p>@endif
