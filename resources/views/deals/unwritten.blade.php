{{-- Accepted work that nobody had terms for, see App\Support\Labour\Undone::unwritten(). Our own people may have done it, so nobody is asked about it, and the list stays closed until somebody opens it. --}}
@if ($without)<details class="more" id="sertsiz"{{ request()->has('sertsiz') ? ' open' : '' }}><summary class="btn quiet">Şərt yazılmayan işlər: {{ $without }}</summary>
<p class="hint">Bu işlər qəbul edilib, amma o günlərdə heç bir usta ilə razılaşma olmayıb. Öz işçiləriniz görübsə, heç nə etmək lazım deyil.@if ($open && $user->editsTerms()) Usta görübsə, razılaşma yazın.@endif</p>
<table class="grid"><thead><tr><th>İş</th><th class="n">Qəbul edilib</th><th>Hansı günlər</th>@if ($open && $user->editsTerms())<th></th>@endif</tr></thead><tbody>
@foreach ($unwritten as $work)@php($line = $lines[$work->id])<tr><td class="what">{{ $line->name }}<span class="hint">{{ $line->code() }}</span></td><td class="n" data-l="Qəbul edilib">{{ qty($work->volume) }} {{ $line->unit }}</td>
<td data-l="Hansı günlər">{{ collect([$work->from_on, $work->to_on])->map(fn (string $day) => Illuminate\Support\Carbon::parse($day)->format('d.m.Y'))->unique()->implode(' – ') }}</td>
@if ($open && $user->editsTerms())<td><a href="{{ route('deals.create', [$project->id, 'nov' => 'hecm', 'movqe' => $line->ref(), 'gun' => substr($work->from_on, 0, 10)]) }}">Razılaşma yaz</a></td>@endif</tr>
@endforeach</tbody></table>
@include('partials.pages', ['list' => $unwritten, 'back' => 'Əvvəlki səhifə', 'next' => 'Növbəti səhifə'])</details>@endif
