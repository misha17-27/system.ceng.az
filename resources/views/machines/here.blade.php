{{-- The machines of a project: what stands there now, and folded away what has left. Ours have nobody who is paid, so this is the only place where they stand. --}}
@php([$marks, $whose] = [$open && $user->marksWorkers(), App\Support\Labour\Machines::owners([...$here, ...$left])])
<section id="texnika"><h2>Texnika</h2>
@if ($here->isEmpty())<p class="empty">İndi ərazidə texnika yoxdur.@if ($marks) Gələndə “Texnika gəldi” düyməsini basın.@endif</p>@else
<table class="grid"><thead><tr><th>Nə</th><th>Kimindir?</th><th>Bina</th><th>Gəlib</th>@if ($marks)<th></th>@endif</tr></thead><tbody>
@foreach ($here as $deal)<tr><td class="what"><strong><a href="{{ route('deals.show', $deal->id) }}">{{ $deal->machine->title() }}</a></strong>@if ($deal->operator)<span class="hint">operator: {{ $deal->operator }}</span>@endif</td>
<td data-l="Kimindir?">{{ $whose[$deal->id] }}</td><td data-l="Bina">{{ $deal->site?->code ?? $deal::EVERYWHERE }}</td><td data-l="Gəlib">{{ $deal->came() }}</td>
@if ($marks)<td>@include('machines.go')</td>@endif</tr>@endforeach</tbody></table>@endif
@if ($left->isNotEmpty() || ! $left->onFirstPage())<details class="more"{{ request()->has('geden') ? ' open' : '' }}><summary class="btn quiet">Gedən texnika</summary>
@foreach ($left as $deal)<a class="row" href="{{ route('deals.show', $deal->id) }}"><strong>{{ $deal->machine->title() }}</strong><span class="hint">{{ $whose[$deal->id] }}, {{ $deal->came() }} – {{ $deal->gone() }}</span></a>@endforeach
@include('partials.pages', ['list' => $left])</details>@endif</section>
