{{-- What it changes in the estimates, line by line, see App\Support\Change\ChangeTable. Whoever sees no sale prices reads the volumes alone. --}}
@if ($rows->isNotEmpty())@php([$user, $sale, $counts] = [auth()->user(), auth()->user()->seesSale(), $turn->may('line')])
{{-- What came to nothing has no "will be", and the estimate may have changed since. --}}
@php($known = App\Support\Change\Entry::isKnown($change))
<section id="movqeler"><h2>Smetada dəyişənlər</h2>
@include('partials.said', ['at' => 'movqeler'])
<table class="grid"><thead><tr><th>Kod</th><th>Ad</th>@if ($known)<th class="n">Müqavilədə</th><th class="n">{{ $change->isOpen() ? 'İndi' : 'Əvvəl' }}</th><th class="n">{{ $change->isOpen() ? 'Olacaq' : 'Oldu' }}</th>@endif<th class="n">Fərq</th>@if ($counts)<th></th>@endif</tr></thead><tbody>
@foreach ($rows as $entry)@php([$row, $unit] = [$entry->row, $entry->row->unit])<tr><td class="code">{{ $row->code() }}</td><td class="what"><strong>{{ $row->about()->name }}</strong><span class="hint">{{ collect([$row->about()->spec, $entry->kind()])->filter()->implode(', ') }}</span></td>
@if ($known)@foreach (['Müqavilədə' => $signed[$row->estimate_line_id] ?? null, $change->isOpen() ? 'İndi' : 'Əvvəl' => $entry->was, $change->isOpen() ? 'Olacaq' : 'Oldu' => $entry->will] as $column => $there)<td class="n" data-l="{{ $column }}"><span>@if ($there === null)<span class="{{ $loop->last ? 'loss' : 'hint' }}">{{ $loop->last ? ($change->isOpen() ? 'çıxır' : 'çıxıb') : 'yoxdur' }}</span>@else @if ($loop->last)<strong>{{ qty($there[0]) }} {{ $unit }}</strong>@else{{ qty($there[0]) }} {{ $unit }}@endif @if ($sale)<br><span class="hint">{{ $there[1] === null ? 'qiymət məlum deyil' : price($there[1]).' AZN' }}</span>@endif @endif</span></td>@endforeach @endif
<td class="n" data-l="Fərq"><span>{{ $entry->more->isZero() ? 'həcm dəyişmir' : ($entry->more->isPositive() ? '+' : '').qty($entry->more)." {$unit}" }}
@if ($sale)<br>@if ($entry->sum === null)<span class="unknown">məbləğ məlum deyil</span>@else{{ $entry->sum->isPositive() ? '+' : '' }}{{ azn($entry->sum) }} AZN @endif @endif
@if ($user->seesCosts())<br><span class="{{ $entry->cost === null ? 'unknown' : 'hint' }}">maya dəyəri {{ $entry->cost === null ? 'məlum deyil' : ($entry->cost->isZero() ? 'dəyişmir' : ($entry->cost->isPositive() ? '+' : '').azn($entry->cost).' AZN') }}</span>@endif</span></td>
@if ($counts)<td><a class="btn quiet" href="{{ App\Support\Change\ChangeCheck::urlOf($row) }}" aria-label="{{ $row->about()->name }}: dəyiş">Dəyiş</a></td>@endif</tr>@endforeach</tbody></table>
@include('partials.pages', ['list' => $rows, 'back' => 'Əvvəlki səhifə', 'next' => 'Növbəti səhifə'])
@if ($counts)<div class="actions" style="margin-top:14px"><a class="btn quiet" href="{{ route('changes.line', $change->id) }}">Mövqe əlavə et</a></div>@endif</section>@endif
