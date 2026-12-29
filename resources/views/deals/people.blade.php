{{-- One row for a person with all his terms in this project. On a phone each of them is a card. --}}
@php($sees = auth()->user()->seesWages())
<table class="grid"><thead><tr><th>Kim</th><th>Nə iş görür?</th>@if ($sees)<th class="n">Razılaşılıb</th><th class="n">Hesablanıb</th><th class="n">Ödənilib</th><th class="n">Borc</th><th class="n">Avans</th>@endif</tr></thead><tbody>
@foreach ($people as $who)@php($performer = $performers[$who])<tr><td class="what"><strong><a href="{{ route('performers.show', $who) }}">{{ $performer->name }}</a></strong><span class="hint">{{ collect([$performer::KINDS[$performer->kind], $performer->speciality])->filter()->implode(', ') }}</span></td>
@include('deals.terms', ['terms' => $deals->get($who, collect()), 'sums' => $sees ? $wages->debt($who, $project->id) : null])</tr>@endforeach</tbody></table>
@include('partials.pages', ['list' => $people, 'back' => 'Əvvəlki səhifə', 'next' => 'Növbəti səhifə'])
