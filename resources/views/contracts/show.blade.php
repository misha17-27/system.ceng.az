@extends('layout')
@section('title', $contract->title())
@section('content')
@php($user = auth()->user())
@php($edits = $user->editsProjects() && ! $project->isClosed())
@php($difference = $contract->difference())
@php($changed = $contract->approvedChanges->isNotEmpty())
<p class="crumb"><a href="{{ route('projects.show', $project->id) }}">{{ $project->title() }}</a></p>
<div class="head"><div><h1>{{ $contract->title() }}</h1><p class="hint">{{ $contract->dated_on->format('d.m.Y') }}. Yazdı: {{ $contract->user->full_name }}</p></div>@if ($edits)<a class="btn quiet" href="{{ route('contracts.edit', $project->id) }}">Düzəliş et</a>@endif</div>
@if ($contract->attachments->isEmpty())<p class="note warning">İmzalanmış müqavilənin faylı hələ əlavə edilməyib.</p>@endif
<dl class="sums"><div><dt>{{ $changed ? 'İndiki məbləğ' : 'Məbləğ' }}, {{ $contract->vat }}</dt><dd>{{ azn($contract->sum()) }} AZN</dd></div>
@if ($changed)<div><dt>İlkin məbləğ</dt><dd>{{ azn($contract->amount) }} AZN</dd></div>@endif
@if ($settled)<div><dt>Sifarişçidən gəlib</dt><dd>{{ azn($settled->came) }} AZN</dd></div><div><dt>{{ $settled->extra->isPositive() ? 'Artıq ödəniş' : 'Müqavilə üzrə qalan məbləğ' }}</dt><dd><a href="{{ route('summary.customers', ['layihe' => $project->id]) }}">{{ azn($settled->extra->isPositive() ? $settled->extra : $settled->rest) }} AZN</a></dd></div>@endif
<div><dt>Müddət</dt><dd>{{ $contract->starts_on->format('d.m.Y') }} – {{ $contract->endsOn()->format('d.m.Y') }}</dd></div>
@if (! $contract->endsOn()->isSameDay($contract->ends_on))<div><dt>İlkin son gün</dt><dd>{{ $contract->ends_on->format('d.m.Y') }}</dd></div>@endif
@if ($contract->advance !== null)<div><dt>Avans</dt><dd>{{ azn($contract->advance) }} AZN</dd></div>@endif
@if ($contract->retention !== null)<div><dt>Tutulma</dt><dd>{{ qty($contract->retention) }}%</dd></div>@endif
@if ($total->count)<div><dt>Smetaların cəmi, indi</dt><dd>{{ azn($total->sale) }} AZN</dd></div>@endif
@if ($user->seesCosts())<div><dt>Plan maya dəyəri (müqavilə günü)</dt><dd>{{ azn($contract->budget) }} AZN</dd></div>
@if ($total->count)<div><dt>Plan maya dəyəri, indi</dt><dd>{{ azn($total->cost) }} AZN @if ($total->incomplete)<span class="partial">natamam</span>@endif</dd></div>@endif @endif</dl>
@if ($settled?->rest->isPositive())<p class="hint">Hələ görülməmiş işlərin pulu da bu qalığa daxil ola bilər.</p>@endif
@if ($user->seesCosts() && $contract->unpriced)<p class="note warning">Müqavilə günü {{ $contract->unpriced }} mövqenin alış və ya işçilik qiyməti məlum deyildi. Onlar plan maya dəyərinə daxil edilməyib.</p>@endif
@if ($difference && ! $difference->isZero())<p class="note">{{ $contract->offer_id ? 'Qəbul edilən təklif' : 'Smetaların cəmi (müqavilə günü)' }}: {{ azn($contract->estimate_amount) }} AZN. Fərq: {{ $difference->isPositive() ? '+' : '' }}{{ azn($difference) }} AZN.<br>Səbəb: {{ $contract->difference_reason }}</p>@endif
<section><h2>Dəyişikliklər</h2>@include('changes.link', ['waiting' => $waiting])</section>
@if ($contract->payment_terms)<section><h2>Ödəniş şərtləri</h2><p class="lines">{{ $contract->payment_terms }}</p></section>@endif
<section><h2>Tərəflər</h2>
<div class="row"><strong>Sifarişçi</strong><span class="hint">{{ collect([$contract->customer_name, $contract->customer_voen ? "VÖEN {$contract->customer_voen}" : null, $contract->customer_address])->filter()->implode(', ') }}</span></div>
@if ($contract->representative)<div class="row"><strong>Sifarişçinin nümayəndəsi</strong><span class="hint">{{ $contract->representative }}</span></div>@endif
<div class="row"><strong>Layihə rəhbəri</strong><span class="hint">{{ $contract->manager->full_name }}</span></div></section>
<section><h2>İmzalanmış müqavilə</h2>
@foreach ($contract->attachments as $file)<div class="row"><strong><a href="{{ route('files.show', $file->id) }}" target="_blank" rel="noopener">{{ $file->original_name }}</a></strong><span class="hint">{{ $file->user->full_name }}, {{ $file->created_at->format('d.m.Y') }}</span>
@if ($edits)@include('partials.danger', ['bag' => "sil{$file->id}", 'action' => route('contracts.detach', [$project->id, $file->id]), 'text' => 'Sil', 'question' => 'Fayl sistemdən silinəcək.', 'yes' => 'Bəli, sil'])@endif</div>@endforeach
@if ($edits)<form class="narrow left" style="margin-top:20px" method="post" action="{{ route('contracts.attach', $project->id) }}" enctype="multipart/form-data">@csrf
@include('partials.input', ['name' => 'file', 'label' => 'Fayl seçin', 'type' => 'file', 'hint' => 'JPG, PNG və ya PDF, ən çox 10 MB.', 'extra' => ['accept' => 'image/jpeg,image/png,application/pdf']])
<button class="btn {{ $contract->attachments->isEmpty() ? '' : 'quiet' }}">Faylı əlavə et</button></form>@endif</section>
@if ($contract->offer_id && $user->seesTenders())<section><h2>Tender</h2><a class="row" href="{{ route('tenders.show', $project->id) }}"><strong>Tender və qiymət təklifləri</strong><span class="hint">Qəbul edilən təklif: versiya {{ $contract->offer->version }}</span></a></section>@endif
@endsection
