@extends('layout')
@section('title', 'Müqavilə dəyişiklikləri')
@section('content')
@php($user = auth()->user())
<p class="crumb"><a href="{{ route('projects.show', $project->id) }}">{{ $project->title() }}</a></p>
<div class="head"><h1>Müqavilə dəyişiklikləri</h1>@if ($asks)<a class="btn" href="{{ route('changes.create', $project->id) }}">Yeni dəyişiklik</a>@endif</div>
@if (! $contract)<p class="empty">Bu layihənin müqaviləsi hələ yazılmayıb. Dəyişiklik imzalanmış müqavilədə nəyin dəyişdiyini göstərir, ona görə əvvəlcə müqavilə yazılmalıdır.@if ($user->editsProjects() && ! $project->isClosed()) <a href="{{ route('contracts.create', $project->id) }}">Müqaviləni yazın</a>@endif</p>
@else
@php($decided = $waiting && $waiting->decided + $waiting->asked ? $waiting : null)
@if ($loose->isNotEmpty())@include('changes.unagreed')@endif
<section @if ($loose->isEmpty()) style="margin-top:0" @endif><h2>{{ $user->seesSale() ? 'Müqavilənin məbləği və müddəti' : 'Müqavilənin müddəti' }}</h2><table class="grid"><thead><tr><th>Müqavilə</th><th class="n">İlkin</th><th class="n">İndi</th><th class="n">Gözləyən dəyişikliklər</th></tr></thead><tbody>
@if ($user->seesSale())<tr><td class="what"><strong>Məbləğ</strong><span class="hint">{{ $contract->vat }}</span></td><td class="n" data-l="İlkin">{{ azn($contract->amount) }} AZN</td><td class="n" data-l="İndi"><strong>{{ azn($contract->sum()) }} AZN</strong></td><td class="n" data-l="Gözləyir">{{ $decided ? ($decided->sum->isPositive() ? '+' : '').azn($decided->sum).' AZN' : 'yoxdur' }}</td></tr>@endif
<tr><td class="what"><strong>Son gün</strong></td><td class="n" data-l="İlkin">{{ $contract->ends_on->format('d.m.Y') }}</td><td class="n" data-l="İndi"><strong>{{ $contract->endsOn()->format('d.m.Y') }}</strong></td><td class="n" data-l="Gözləyir">{{ $decided ? App\Models\Change::inDays($decided->days) : 'yoxdur' }}</td></tr></tbody></table>
@if ($waiting?->counting)<p class="hint">Daha {{ $waiting->counting }} sorğu hesablanır. {{ $waiting->counting === 1 ? 'Onun' : 'Onların' }} {{ $user->seesSale() ? 'məbləği və müddəti' : 'müddəti' }} hələ dəqiq deyil və burada yoxdur.</p>@endif</section>
<section id="sorgular"><h2>Sorğular</h2>
@forelse ($changes as $change)@php($sum = $amounts[$change->id] ?? null)
@php($more = collect([match (true) { $sum === null => null, $change->is_partial && $change->amount === null => 'məbləğin fərqi natamam', $sum->isZero() => null, default => ($sum->isPositive() ? '+' : '').azn($sum).' AZN' }, $change->days ? $change::inDays($change->days) : null])->filter()->implode(', '))<a class="row long" href="{{ route('changes.show', $change->id) }}"><strong>№ {{ $change->number }}. {{ Str::limit($change->what, 140) }}</strong><span class="hint">{{ $change->place() }}. {{ $change->user->full_name }}, {{ $change->created_at->format('d.m.Y') }}@if ($more)<br>{{ $more }}@endif</span>@include('partials.status', ['status' => $change->status, 'names' => $change::STATUSES])</a>
@empty<p class="empty">Hələ dəyişiklik yoxdur.@if ($asks) Sifarişçi əlavə iş istəyibsə və ya həcm, qiymət, müddət dəyişirsə, “Yeni dəyişiklik” düyməsini basın.@endif</p>@endforelse
@include('partials.pages', ['list' => $changes])</section>
@endif
@endsection
