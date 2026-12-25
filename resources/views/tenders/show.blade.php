@extends('layout')
@section('title', $project->title())
@section('content')
@php($user = auth()->user())
@php($offer = $project->offers->first())
@php($left = $tender->daysLeft())
@php($runs = $user->editsProjects())
@php($prices = $user->editsOffers())
<p class="crumb"><a href="{{ route('tenders', $project->status === 'tender' ? [] : ['hal' => 'arxiv']) }}">{{ $project->status === 'tender' ? 'Tenderlər' : 'Tender arxivi' }}</a></p>
<div class="head"><div><span class="code">{{ $project->code }}</span> @include('partials.status', ['status' => $tender->state(), 'names' => $tender::STATUSES])<h1>{{ $project->name }}</h1>
<p class="hint">{{ collect([$project->customer->name, $tender->representative, $project->address])->filter()->implode(', ') }}</p></div>
@if ($open && $runs)<a class="btn quiet" href="{{ route('tenders.edit', $project->id) }}">Düzəliş et</a>@endif</div>
<dl class="sums small">@if ($tender->number)<div><dt>Tender nömrəsi</dt><dd>{{ $tender->number }}</dd></div>@endif
@if ($tender->due_on)<div><dt>Təklifin son tarixi</dt><dd class="{{ $left !== null && $left < 0 ? 'loss' : '' }}">{{ $tender->due_on->format('d.m.Y') }}@if ($left !== null) <span class="partial">{{ $tender->leftName() }}</span>@endif</dd></div>@endif
<div><dt>Məsul şəxs</dt><dd>{{ $tender->responsible->full_name }}</dd></div></dl>
@if (! $open)<p class="note {{ $tender->outcome === 'accepted' ? 'success' : 'warning' }}">{{ $tender::OUTCOMES[$tender->outcome] }}: {{ $tender->decided_on->format('d.m.Y') }}@if ($tender->offer), versiya {{ $tender->offer->version }}, {{ azn($tender->offer->amount) }} AZN @endif @if ($tender->reason)<br>Səbəb: {{ $tender->reason }}@endif</p>@endif
@switch ($next)
@case ('estimate')<p>Növbəti addım: {{ $prices ? 'smetanı yükləyin. Hazır smeta yoxdursa, işləri və materialları əl ilə yazın.' : 'smeta mühəndisi smetanı yükləməlidir.' }}</p>
@if ($prices)<div class="actions"><a class="btn" href="{{ route('estimates.create', $project->id) }}">Smeta yüklə</a><a class="btn quiet" href="{{ route('estimates.blank', $project->id) }}">Smetanı əl ilə yaz</a></div>@endif @break
@case ('offer')<p>Növbəti addım: {{ $prices ? 'smeta əsasında sifarişçi üçün qiymət təklifi hazırlayın.' : 'smeta mühəndisi qiymət təklifini hazırlamalıdır.' }}</p>
@if ($prices)<form method="post" action="{{ route('offers.start', $project->id) }}">@csrf @include('partials.once')<button class="btn">Qiymət təklifi hazırla</button></form>@endif @break
@case ('version')<p>Növbəti addım: {{ match ($offer->status) {
    'sent' => $user->isDirector() ? 'təklifi yoxlayın və təsdiqləyin.' : 'rəhbər təklifi təsdiqləməlidir.',
    'approved' => $runs ? 'təklifi sifarişçiyə göndərin və təqdim etdiyiniz günü yazın.' : 'layihə rəhbəri təklifi sifarişçiyə təqdim etməlidir.',
    'returned' => 'rəhbər təklifi geri qaytarıb. '.($prices ? 'Qiymətləri düzəldin.' : 'Smeta mühəndisi qiymətləri düzəltməlidir.'),
    default => $prices ? 'qiymətləri yazın və təklifi təsdiqə göndərin.' : 'smeta mühəndisi qiymətləri yazıb təklifi təsdiqə göndərməlidir.',
} }}</p>
<div class="actions"><a class="btn" href="{{ route('offers.show', $offer->id) }}">Təklifi aç (versiya {{ $offer->version }})</a></div>@break
@case ('outcome')<p>{{ $runs ? 'Təklif sifarişçidədir. Cavab gələndə nəticəni yazın.' : 'Təklif sifarişçidədir, cavab gözlənilir.' }}</p>
@if ($runs)<div class="actions"><a class="btn" href="{{ route('tenders.outcome', $project->id) }}">Nəticəni yaz</a></div>@endif @break
@case ('contract')<p>Növbəti addım: {{ $runs ? 'müqaviləni yazın. Bundan sonra tender layihəyə çevriləcək.' : 'layihə rəhbəri müqaviləni yazmalıdır.' }}</p>
@if ($runs)<div class="actions"><a class="btn" href="{{ route('contracts.create', $project->id) }}">Müqaviləni yaz</a></div>@endif @break
@case ('project')<p>Müqavilə imzalanıb, iş layihə səhifəsində davam edir.</p>
<div class="actions"><a class="btn" href="{{ route('projects.show', $project->id) }}">Layihəyə keç</a></div>
@endswitch
{{-- It is their turn, and they find no button. What the right shows besides the prices is not named on this page. --}}
@if (! $prices && $user->hasRole(App\Support\Role::Estimator) && (in_array($next, ['estimate', 'offer'], true) || ($next === 'version' && $offer->isOpen())))<p class="note warning">Bunun üçün qiymətləri görmək icazəniz olmalıdır. Onu rəhbər “Əməkdaşlar” bölməsində verir.</p>@endif

<section><div class="head"><h2>Qiymət təklifi</h2><div class="actions">@if ($open && $offer?->isApproved() && $prices)<form method="post" action="{{ route('offers.start', $project->id) }}">@csrf @include('partials.once')<button class="btn quiet">Yeni versiya hazırla</button></form>@endif
@if ($open && $next !== 'outcome' && $runs)<a class="btn quiet" href="{{ route('tenders.outcome', $project->id) }}">Nəticəni yaz</a>@endif</div></div>
@forelse ($project->offers as $version)@php($before = $project->offers[$loop->index + 1] ?? null)<a class="row" href="{{ route('offers.show', $version->id) }}"><strong>Versiya {{ $version->version }}</strong><span class="hint">{{ $version->user->full_name }}, {{ $version->created_at->format('d.m.Y') }}
@if ($version->amount !== null)<br>{{ azn($version->amount) }} AZN @if ($before)@php($change = Brick\Math\BigDecimal::of($version->amount)->minus($before->amount))({{ $change->isNegative() ? '' : '+' }}{{ azn($change) }})@endif @endif</span>@include('partials.status', ['status' => $version->state(), 'names' => $version::STATUSES])</a>
@empty<p class="empty">Hələ təklif yoxdur. O, smeta əsasında hazırlanır.</p>@endforelse</section>

<section><div class="head"><h2>Smetalar</h2>@if ($open && $next !== 'estimate' && $prices)<div class="actions"><a class="btn quiet" href="{{ route('estimates.create', $project->id) }}">Smeta yüklə</a><a class="btn quiet" href="{{ route('estimates.blank', $project->id) }}">Əl ilə yaz</a></div>@endif</div>
@forelse ($estimates as ['estimate' => $estimate, 'total' => $sum])<a class="row" href="{{ route('estimates.show', $estimate->id) }}"><strong>Smeta {{ $estimate->number }}</strong><span class="hint">{{ collect([$estimate->dated_on?->format('d.m.Y'), "{$sum->count} mövqe", $estimate->vat])->filter()->implode(', ') }}@if ($sum->unpriced)<br>{{ $sum->unpriced }} mövqenin satış qiyməti yoxdur @endif</span><b>{{ azn($sum->sale) }} AZN</b></a>
@empty<p class="empty">Hələ smeta yoxdur.</p>@endforelse</section>
@include('check.section')
<section><h2>Əraziyə baxış</h2>
<a class="row" href="{{ route('preparations', $project->id) }}"><strong>Baxış qeydləri</strong><span class="hint">Obyektin vəziyyəti, giriş məhdudiyyətləri, ölçülər və fotolar</span>@if ($visited)<b>{{ $visited->dated_on->format('d.m.Y') }}</b>@endif</a></section>

<section id="fayllar"><h2>Fayllar</h2>
@include('partials.said', ['at' => 'fayllar'])
@forelse ($tender->attachments as $file)<div class="row"><strong><a href="{{ route('files.show', $file->id) }}" target="_blank" rel="noopener">{{ $file->original_name }}</a></strong><span class="hint">{{ $file->user->full_name }}, {{ $file->created_at->format('d.m.Y') }}</span>
@if ($open)<div class="actions">@include('partials.danger', ['bag' => "sil{$file->id}", 'action' => route('tenders.detach', [$project->id, $file->id]), 'text' => 'Sil', 'question' => 'Fayl sistemdən silinəcək.', 'yes' => 'Bəli, sil', 'deletes' => true])</div>@endif</div>
@empty<p class="empty">Sifarişçinin göndərdiyi faylları burada saxlayın: tender sənədləri, smeta, yazışma. Cizgilərin yeri “Cizgi ilə yoxlama” bölməsidir.</p>@endforelse
@if (! $project->isClosed())@php($wrong = collect($errors->getBag('fayllar')->all())->unique())
<form class="narrow left" style="margin-top:20px" method="post" action="{{ route('tenders.attach', $project->id) }}" enctype="multipart/form-data">@csrf
<div class="field @if ($wrong->isNotEmpty()) bad @endif"><label for="files">Fayl seçin</label><input id="files" type="file" name="files[]" multiple required accept=".pdf,.docx,.xlsx,.dwg,.jpg,.jpeg,.png"><div class="hint">PDF, DOCX, XLSX, DWG, JPG və ya PNG. Hər biri ən çox 10 MB, bir dəfəyə {{ $files }} fayla qədər.</div>
@foreach ($wrong as $message)<p class="wrong" role="alert">{{ $message }}</p>@endforeach @if ($errors->getBag('fayllar')->has('files.*'))<p class="wrong">Heç bir fayl əlavə edilmədi. Uyğun faylları yenidən seçin.</p>@endif</div><button class="btn quiet">Faylları əlavə et</button></form>@endif</section>

<section><div class="head"><h2>Binalar və sahələr</h2>@if ($open && $runs)<a class="btn quiet" href="{{ route('sites.create', $project->id) }}">Bina əlavə et</a>@endif</div>
@foreach ($project->sites as $site)<div class="row"><strong><span class="code">{{ $site->code }}</span> {{ $site->name }}</strong>@if ($open && $runs && $site->code !== $site::GENERAL)<span class="hint"><a href="{{ route('sites.edit', [$project->id, $site->id]) }}" aria-label="{{ $site->code }}: adını dəyiş">Adını dəyiş</a></span>@endif</div>@endforeach</section>
<section><h2>Komanda</h2>
@foreach ($project->members->sortBy('id') as $person)<div class="row"><strong>{{ $person->full_name }}</strong><span class="hint">{{ $person->roleNames() }}</span></div>@endforeach</section>
@if (! $open && $project->isTender() && $runs)<div class="actions" style="margin-top:28px">@include('partials.danger', ['bag' => 'ac', 'action' => route('tenders.reopen', $project->id), 'text' => 'Tenderi yenidən aç', 'question' => 'Nəticə silinəcək və tender yenidən işə qayıdacaq. Əvvəlki nəticə jurnalda qalacaq. Niyə açırsınız?', 'yes' => 'Bəli, yenidən aç'])</div>@endif
@endsection
