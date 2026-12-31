@extends('layout')
@section('title', 'Sifarişçi')
@section('content')
<div class="narrow"><p class="crumb"><a href="{{ route('customers') }}">Sifarişçilər</a></p><h1>{{ $customer->name ?? 'Yeni sifarişçi' }}</h1>
<form method="post" action="{{ $customer->exists ? route('customers.update', $customer) : route('customers.store') }}">@csrf @if ($customer->exists) @method('put')@include('partials.mark')@else @include('partials.once') @endif
@include('partials.input', ['name' => 'name', 'label' => 'Ad', 'value' => $customer->name])
@include('partials.input', ['name' => 'sector', 'label' => 'Sektor', 'value' => $customer->sector, 'options' => $customer::SECTORS])
@include('partials.input', ['name' => 'voen', 'label' => 'VÖEN', 'value' => $customer->voen, 'optional' => true])
@include('partials.input', ['name' => 'contact', 'label' => 'Əlaqə şəxsi', 'value' => $customer->contact, 'optional' => true])
@include('partials.input', ['name' => 'phone', 'label' => 'Telefon', 'type' => 'tel', 'value' => $customer->phone, 'optional' => true])
@include('partials.input', ['name' => 'email', 'label' => 'E-poçt', 'type' => 'email', 'value' => $customer->email, 'optional' => true])
@include('partials.input', ['name' => 'address', 'label' => 'Ünvan', 'value' => $customer->address, 'optional' => true])
<button class="btn">Yadda saxla</button></form></div>
@if ($customer->exists)<section><div class="head"><h2>Tenderlər, layihələr və müqavilələr</h2>@can('see-settlements')@if ($projects->contains(fn ($project) => ! $project->isTender()))<a class="btn quiet" href="{{ route('summary.customers', ['sifarisci' => $customer->id]) }}">Sifarişçi ilə hesablaşma</a>@endif @endcan</div>
@forelse ($projects as $project)<a class="row" href="{{ $project->url() }}"><strong><span class="code">{{ $project->code }}</span> {{ $project->name }}</strong><span class="hint">@if ($project->contract){{ $project->contract->title() }}, {{ $project->contract->dated_on->format('d.m.Y') }}, {{ azn($project->contract->sum()) }} AZN @else{{ $project->isTender() ? collect(['Tender', $project->tender->number ? "№ {$project->tender->number}" : null])->filter()->implode(' ') : 'Müqavilə yazılmayıb' }}@endif
@if ($settled && in_array($project->id, $signed, true))@php($his = $settled->of($project->id))@if ($his->first !== null || $his->came->isPositive())<br>{{ collect([$his->now !== null && ! $his->changes->isZero() ? 'indiki məbləğ '.azn($his->now) : null, 'gəlib '.azn($his->came), $his->now === null ? null : ($his->extra->isPositive() ? 'artıq ödəniş '.azn($his->extra) : 'qalıb '.azn($his->rest))])->filter()->implode(', ') }} AZN @endif @endif</span>
@if ($project->isTender())@include('partials.status', ['status' => $project->tender->state(), 'names' => App\Models\Tender::STATUSES])@else<span class="tag {{ $project->status }}">{{ $project::STATUSES[$project->status] }}</span>@endif</a>
@empty<p class="empty">Bu sifarişçi üçün hələ tender və ya layihə yoxdur.</p>@endforelse
{{-- The same sums as in the report, of all his projects together. --}}
@if ($settled)@php($all = fn (string $what) => App\Support\Money\Debts::sum(array_filter(array_map(fn (int $id) => $settled->of($id)->{$what}, $signed))))<dl class="sums small"><div><dt>İndiki məbləğ, cəmi</dt><dd>{{ azn($all('now')) }} AZN</dd></div><div><dt>Gəlib, cəmi</dt><dd>{{ azn($all('came')) }} AZN</dd></div><div><dt>Müqavilə üzrə qalan məbləğ</dt><dd>{{ azn($all('rest')) }} AZN</dd></div>@if ($all('extra')->isPositive())<div><dt>Artıq ödəniş</dt><dd>{{ azn($all('extra')) }} AZN</dd></div>@endif</dl>@endif</section>
<section><h2>Sistemə giriş</h2>
@forelse ($guests as $guest)<div class="row"><strong>{{ $guest->full_name }}</strong><span class="hint">{{ $guest->memberProjects->map(fn ($project) => $project->title().(($does = App\Support\Approval\ApprovalRules::answersFor($guest, $project)) ? " ({$does})" : ''))->implode(', ') }}<br>
{{-- Whoever has a password of their own was here before the sign-ins were written down. Of a password that was given, for the first time or anew, it is only known that nobody has come with it. --}}
@if ($guest->signed_in_at)Son giriş: {{ $guest->signed_in_at->format('d.m.Y H:i') }} @else{{ $guest->must_change_password ? 'Verilən parolla hələ daxil olmayıb' : 'Son giriş: məlum deyil' }}@endif</span>@unless ($guest->is_active)<span class="tag closed">Deaktiv</span>@endunless</div>
@empty<p class="empty">Sifarişçidən hələ heç kimə giriş verilməyib.</p>@endforelse
<p class="hint">@can('manage-users')Giriş vermək üçün <a href="{{ route('users') }}">“Əməkdaşlar” bölməsində</a> hesab yaradın: “Sifarişçi” rolunu və layihəni seçin.@else Girişi rəhbər və ya administrator “Əməkdaşlar” bölməsində verir (rol: Sifarişçi).@endcan</p></section>@endif
@endsection
