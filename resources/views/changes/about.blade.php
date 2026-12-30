{{-- What was asked for, in the words of whoever has written it. --}}
<section style="margin-top:22px"><h2>Nə dəyişir və niyə?</h2><p class="lines">{{ $change->what }}</p>
<dl class="facts"><div><dt>Harada</dt><dd>{{ $change->place() }}</dd></div><div><dt>Kim istəyib</dt><dd>{{ $change::ASKED_BY[$change->asked_by] }}</dd></div>
@if ($change->done_quantity !== null)<div><dt>Artıq görülüb</dt><dd>{{ qty($change->done_quantity) }} {{ $change->done_unit }}</dd></div>@endif
@if ($change->note && auth()->user()->seesSale())<div><dt>Rəy</dt><dd class="lines">{{ $change->note }}</dd></div>@endif</dl>
@if ($turn->may('edit'))<a class="btn quiet" href="{{ route('changes.edit', $change->id) }}">Düzəliş et</a>@endif</section>
