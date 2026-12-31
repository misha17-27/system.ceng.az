@extends('layout')
@section('title', $performer->name)
@section('content')
@php($user = auth()->user())
<p class="crumb"><a href="{{ route('performers') }}">Ustalar və podratçılar</a></p>
<div class="head"><div><h1>{{ $performer->name }}</h1><p class="hint">{{ $performer->trade() }}</p></div>@can('mark-workers')<a class="btn quiet" href="{{ route('performers.edit', $performer->id) }}">Düzəliş et</a>@endcan</div>
@if ($performer->phone || $performer->note || $performer->crew || $performer->people->isNotEmpty())<dl class="facts">
@if ($performer->phone)<div><dt>Telefon</dt><dd><a href="tel:{{ preg_replace('/[^0-9+]/', '', $performer->phone) }}">{{ $performer->phone }}</a></dd></div>@endif
@if ($performer->crew)<div><dt>Briqada</dt><dd><a href="{{ route('performers.show', $performer->crew_id) }}">{{ $performer->crew->name }}</a></dd></div>@endif
@if ($performer->people->isNotEmpty())<div><dt>Briqadadakı ustalar</dt><dd>@foreach ($performer->people as $person)<a href="{{ route('performers.show', $person->id) }}">{{ $person->name }}</a>@if (! $loop->last), @endif @endforeach</dd></div>@endif
@if ($performer->note)<div><dt>Qeyd</dt><dd>{{ $performer->note }}</dd></div>@endif</dl>@endif
@if ($rents)<p class="note">Texnikasını icarəyə verir. Onun invoysunu və ya qəbzini ödənişə əlavə edin, ayrıca invoys kimi yazmayın: xərc iki dəfə sayılar.</p>
@elseif ($performer->kind === 'company')<p class="note">Kim invoys göndərirsə, o təchizatçıdır: onun invoyslarını @can('see-purchases')<a href="{{ route('suppliers') }}">“Təchizatçılar” bölməsində</a>@else “Təchizatçılar” bölməsində @endcan yazın.</p>@endif
<section id="layiheler"><div class="head"><h2>Layihələr</h2>@if ($wages && $projects->isNotEmpty())<a class="btn quiet" href="{{ route('summary.statement', ['kim' => "u{$performer->id}"]) }}">Hesablaşma çıxarışı</a>@endif</div>
@if ($projects->isEmpty())<p class="empty">{{ $isElsewhere ? 'Sizin layihələrdə onunla razılaşma yoxdur, amma başqa layihədə var.' : 'Onunla hələ razılaşma yoxdur. '.App\Support\Labour\Performers::begin($user) }}</p>
@else
<table class="grid"><thead><tr><th>Layihə</th><th>Nə iş görür?</th>@if ($wages)<th class="n">Razılaşılıb</th><th class="n">Hesablanıb</th><th class="n">Ödənilib</th><th class="n">Borc</th><th class="n">Avans</th>@endif</tr></thead><tbody>
@foreach ($projects as $project)<tr><td class="what"><strong><a href="{{ route('deals', $project->id) }}">{{ $project->title() }}</a></strong></td>
@include('deals.terms', ['terms' => $deals[$project->id], 'sums' => $wages?->debt($performer->id, $project->id)])</tr>@endforeach</tbody></table>
@if ($isElsewhere)<p class="hint">Onun başqa layihədə də razılaşması var.</p>@endif
@if ($wages)@php($owed = $projects->map(fn ($project) => $wages->debt($performer->id, $project->id)))
<dl class="sums"><div><dt>Ona borc, bütün layihələr üzrə</dt><dd>{{ azn(App\Support\Money\Debts::sum($owed->pluck('debt'))) }} AZN</dd></div><div><dt>Artıq avans, bütün layihələr üzrə</dt><dd>{{ azn(App\Support\Money\Debts::sum($owed->pluck('advance'))) }} AZN</dd></div></dl>
<p class="hint">Bir layihənin avansı başqa layihənin borcunu bağlamır, ona görə bu iki məbləğ bir-birindən çıxılmır.</p>@endif
@endif</section>
@includeWhen($wages, 'performers.payments')
@if ($canDrop && $user->marksWorkers())<section>@include('partials.danger', ['bag' => 'sil', 'action' => route('performers.drop', $performer->id), 'text' => 'Kartı sil', 'question' => 'Onunla heç bir layihədə razılaşma yoxdur. Kart siyahıdan silinsin?', 'yes' => 'Bəli, sil', 'deletes' => true])</section>@elseif ($kept && $user->marksWorkers())<p class="hint">{{ $kept }}</p>@endif
@endsection
