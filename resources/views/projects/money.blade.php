@php([$user, $costs, $cash] = [auth()->user(), auth()->user()->seesCosts(), auth()->user()->seesCash()])
{{-- Whoever may not know what masters earn sees no sum that has it in it either: it could be counted out of the others. Only the cost of the whole project stands there for everybody who sees costs. --}}
@php([$isClosed, $parts] = $money ? [$money->isClosedTo($user), $money->partsFor($user)] : [false, []])
{{-- Only the manager and the director are asked whether it is the same work, and in a closed project nobody is. --}}
@php($answers = $user->approvesReports() && ! $project->isClosed())
{{-- Every figure opens what it is made of, and there stands the same sum. --}}
<dl class="sums">@if ($settled)@php($customer = route('summary.customers', ['layihe' => $project->id]))<div><dt>Sifarişçidən gəlib</dt><dd><a href="{{ $customer }}">{{ azn($settled->came) }} AZN</a></dd></div>
@if ($settled->now !== null)<div><dt>{{ $settled->extra->isPositive() ? 'Artıq ödəniş' : 'Müqavilə üzrə qalan məbləğ' }}</dt><dd><a href="{{ $customer }}">{{ azn($settled->extra->isPositive() ? $settled->extra : $settled->rest) }} AZN</a></dd></div>@endif @endif
@if ($cash)<div><dt>Alınıb, invoyslar üzrə</dt><dd>{{ azn($money->invoiced) }} AZN</dd></div>@endif
@if ($costs)<div><dt>Faktiki maya dəyəri</dt><dd>@if ($money->cost() === null)<span class="unknown">məlum deyil</span>@else<a href="{{ route('summary.costs', ['layihe' => $project->id, 'dovr' => 'butun']) }}">{{ azn($money->cost()) }} AZN</a> @if ($money->isPart())<span class="partial">natamam</span>@endif @endif
@if (! $isClosed && $money->wages->twice->isPositive())<br>@if ($answers)<a class="partial" href="{{ route('deals', $project->id) }}#ne-etmeli">Təkrar ola bilər: {{ azn($money->wages->twice) }} AZN</a>@else<span class="partial">Təkrar ola bilər: {{ azn($money->wages->twice) }} AZN</span>@endif @endif</dd></div>
<div><dt>Gözlənilən nəticə</dt><dd>@if ($expected === null)<a href="{{ route('projects.result', $project->id) }}" class="unknown">məlum deyil</a>@else<a href="{{ route('projects.result', $project->id) }}">{{ azn($expected->result) }} AZN</a> @if ($expected->isPart)<span class="partial">natamam</span>@endif @endif</dd></div>
<div><dt>Qalan materialın dəyəri</dt><dd>@if ($money->stockValue() === null)<span class="unknown">məlum deyil</span>@else{{ azn($money->stockValue()) }} AZN @if ($money->stockUnknown())<span class="partial">natamam</span>@endif @endif</dd></div>@endif
@if ($settled && $cash && $user->seesWages())<div><dt>Pul axını</dt><dd>{{ azn($money->flow()) }} AZN</dd></div>@endif</dl>
@if ($costs)<p class="hint">Bu məbləğlər fərqli şeyləri göstərir və bir-biri ilə toplanmır. Maya dəyərinin nədən yığıldığı “Bütün xərclər” hesabatında yazılıb.</p>@if (! $isClosed && $money->wages->twice->isPositive() && ! $answers)<p class="hint">Təkrar ola bilər: təchizatçının invoysundakı montaj ilə ustanın gördüyü iş eyni ola bilər.</p>@endif @endif
@php([$unpriced, $reasons] = [$costs ? $money->unpriced() : [], $costs && ! $isClosed ? $money->undone() : collect()])
@if ($unpriced || $costs && $money->isPart())<div class="note warning" style="margin-bottom:16px">Natamam hesab, çünki:<ul>
@if ($unpriced)<li>Alış qiyməti məlum deyil: @foreach (App\Support\Supply\Items::many($project, array_slice($unpriced, 0, 5)) as $item)<a href="{{ route('stock.item', [$project->id, $item->ref()]) }}">{{ $item->name }} ({{ $item->code() }})</a>{{ $loop->last ? '' : '; ' }}@endforeach @if (count($unpriced) > 5) və <a href="{{ route('stock', $project->id) }}">daha {{ count($unpriced) - 5 }}</a>@endif. @if ($user->editsMoney() && ! $project->isClosed())<a href="{{ route('invoices.create') }}">İnvoysu yazın</a>, qiymət özü görünəcək.@else İnvoys yazılanda qiymət özü görünəcək.@endif</li>
@endif
@if ($isClosed && $money->wages->isPart)<li>Bəzi iş haqları hələ məlum deyil.</li>@endif
@include('deals.reasons')</ul></div>@endif
@if ($cash)@php([$total, $hasAdvance] = [fn (string $what) => App\Support\Money\Debts::sum(array_column($parts, $what)), array_filter($parts, fn (object $part) => $part->advance->isPositive()) !== []])
@php($lists = ['suppliers' => route('invoices', ['q' => $project->code]), 'performers' => route('deals', $project->id), 'expenses' => route('expenses', ['q' => $project->code])])
<table class="grid"><thead><tr><th>Kimə, AZN</th><th class="n">Ödənilib</th><th class="n">Borc</th>@if ($hasAdvance)<th class="n">Avans</th>@endif</tr></thead><tbody>
@foreach ($parts as $name => $part)<tr><td class="what"><strong><a href="{{ $lists[$name] }}">{{ $money::PARTS[$name] }}</a></strong></td><td class="n" data-l="Ödənilib">{{ azn($part->paid) }}</td><td class="n" data-l="Borc"><strong>{{ azn($part->debt) }}</strong></td>@if ($hasAdvance)<td class="n" data-l="Avans">{{ azn($part->advance) }}</td>@endif</tr>@endforeach
@unless ($isClosed)<tr><td class="what"><strong>Cəmi</strong></td><td class="n" data-l="Ödənilib">@if ($user->isDirector())<a href="{{ route('panel.show', [$project->id, 'odenilib']) }}">{{ azn($total('paid')) }}</a>@else{{ azn($total('paid')) }}@endif</td>
<td class="n" data-l="Borc"><strong><a href="{{ route('summary.statement', ['layihe' => $project->id]) }}">{{ azn($total('debt')) }}</a></strong></td>@if ($hasAdvance)<td class="n" data-l="Avans">{{ azn($total('advance')) }}</td>@endif</tr>@endunless</tbody></table>
@if ($isClosed)<p class="hint">Bəzi məbləğlər sizə bağlıdır, ona görə ümumi cəm göstərilmir.</p>@endif @endif
