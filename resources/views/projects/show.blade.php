@extends('layout')
@section('title', $project->title())
@section('content')
@php($edits = auth()->user()->editsProjects() && ! $project->isClosed())
<p class="crumb"><a href="{{ route('home') }}">Layihələr</a></p>
<div class="head"><div><span class="code">{{ $project->code }}</span> <span class="tag {{ $project->status }}">{{ $project::STATUSES[$project->status] }}</span><h1>{{ $project->name }}</h1>
<p class="hint">{{ collect([$project->customer->name, $project->address])->filter()->implode(', ') }}@if ($project->starts_on)<br>{{ $project->starts_on->format('d.m.Y') }}@if ($project->ends_on) – {{ $project->ends_on->format('d.m.Y') }}@endif @endif
@if ($project->ends_on && auth()->user()->seesChanges() && $project->contract?->endsOn()->isSameDay($project->ends_on) === false)<br>Müqavilə üzrə son gün: {{ $project->contract->endsOn()->format('d.m.Y') }}@endif @if ($project->handed_on)<br>Təhvil verilib: {{ $project->handed_on->format('d.m.Y') }}@endif</p></div>
@if ($edits)<a class="btn quiet" href="{{ route('projects.edit', $project->id) }}">Düzəliş et</a>@endif</div>
@can('see-estimates')
@can('see-sale')@include('partials.totals')@endcan
@if ($check && auth()->user()->seesCosts())@include('check.included')@endif

@php($asks = auth()->user()->editsRequests() && ! $project->isClosed())
@php($writes = auth()->user()->writesReports() && ! $project->isClosed())
@php($first = match (true) { $writes && ! auth()->user()->editsProjects() => 'report', $asks && ($estimates->isNotEmpty() || auth()->user()->cannot('import-estimates')) => 'request', $estimates->isEmpty() && auth()->user()->can('import-estimates') => 'estimate', default => 'money' })
@php($percent = $progress->percent())
<section><h2>İcra faizi</h2><div class="progress">@if ($percent === null)<p>{{ $total->count ? 'Faiz hesablanmır: smetaların satış dəyəri sıfırdır.' : 'Faiz hesablanmır: bu layihədə hələ smeta yoxdur.' }}</p>
@else<b>{{ qty($percent) }}%</b><progress max="100" value="{{ $percent }}" aria-label="İcra faizi"></progress><p class="hint">@can('see-sale')Görülən iş: {{ azn($progress->done) }} AZN, smetalar üzrə: {{ azn($progress->plan) }} AZN. @endcan Təsdiqlənmiş gündəlik hesabatlara görə.</p>@include('changes.since', ['mayOpen' => auth()->user()->seesChanges()])@endif</div></section>
@can('see-reports')<section><div class="head"><h2>Gündəlik hesabat</h2>@if ($writes)<a class="btn {{ $first === 'report' ? '' : 'quiet' }}" href="{{ route('reports.create', $project->id) }}">Hesabat yaz</a>@endif</div>
<a class="row" href="{{ route('reports', $project->id) }}"><strong>Gündəlik hesabatlar</strong><span class="hint">Hər gün görülən işlər, material və fotolar</span>@if ($waiting)<span class="tag preparing">{{ $waiting }} təsdiq gözləyir</span>@endif</a>
<a class="row" href="{{ route('attendance', $project->id) }}"><strong>Kim gəlib?</strong><span class="hint">Davamiyyət: ərazidə kim işləyib, kim gəlməyib</span>@if ($came !== null)<b>bu gün {{ $came }} nəfər</b>@endif</a>
{{-- The foreman has no section about the contract, and it is the foreman who is asked for more on the site. --}}
@if ($project->contract && auth()->user()->seesChanges() && ! auth()->user()->seesContracts())@include('changes.link', ['waiting' => $changes, 'progress' => $progress])@endif</section>@endcan
@can('see-workers')<section><h2>Ustalar və texnika</h2>
<a class="row" href="{{ route('deals', $project->id) }}"><strong>Ustalar, briqadalar, podratçılar və texnika</strong><span class="hint">Kim hansı işi görür, hansı texnika ərazidədir və haqqı necə hesablanır</span></a></section>@endcan
@can('see-tasks')<section><div class="head"><h2>Tapşırıqlar</h2>@if (auth()->user()->editsTasks() && ! $project->isClosed())<a class="btn quiet" href="{{ route('tasks.create', $project->id) }}">Tapşırıq ver</a>@endif</div>
<a class="row" href="{{ route('tasks', ['layihe' => $project->id]) }}"><strong>Layihənin tapşırıqları</strong><span class="hint">Kim nəyi hansı tarixə qədər etməlidir</span>@if ($late)<span class="tag loss">{{ $late }} vaxtı keçib</span>@endif</a></section>@endcan
@can('see-preparations')<section><h2>Hazırlıq</h2>
@php([$behind, $left] = [$preparations->get('late', 0), $preparations->only(['new', 'working', 'late'])->sum()])
<a class="row" href="{{ route('preparations', $project->id) }}"><strong>Hazırlıq işləri</strong><span class="hint">İş başlamazdan əvvəl ərazidə nə hazır olmalıdır və kim cavab verir</span>@if ($behind)<span class="tag loss">{{ $behind }} vaxtı keçib</span>@elseif ($left)<span class="tag preparing">{{ $left }} açıq iş</span>@elseif ($preparations->get('done'))<span class="tag active">hazırdır</span>@endif</a>
<a class="row" href="{{ route('preparations', $project->id) }}#baxis"><strong>Əraziyə baxış</strong><span class="hint">Obyektin vəziyyəti, giriş məhdudiyyətləri, ölçülər və fotolar</span>@if ($visited)<b>{{ $visited->dated_on->format('d.m.Y') }}</b>@endif</a></section>@endcan
@can('see-schedule')<section><h2>İş qrafiki</h2>
<a class="row" href="{{ route('schedule', $project->id) }}"><strong>İşlərin qrafiki</strong><span class="hint">Hansı iş nə vaxt başlayır, nə vaxt bitir və hansı material nə vaxta lazımdır. @if ($schedule?->endsOn())<br>Plan üzrə son gün: {{ $schedule->endsOn()->format('d.m.Y') }}@if ($schedule->delay()), <span class="loss">gözlənilən: {{ $schedule->expectedOn()->format('d.m.Y') }}</span>@endif @endif</span>@if ($schedule?->late()->isNotEmpty())<span class="tag loss">{{ $schedule->late()->count() }} iş geri qalır</span>@elseif ($schedule?->works->isEmpty())<span class="tag preparing">təsdiq gözləyir</span>@elseif ($schedule && $project->isGoingOn())<span class="tag active">plan üzrə</span>@endif</a></section>@endcan
<section><div class="head"><h2>Material və anbar</h2>@if ($asks)<a class="btn {{ $first === 'request' ? '' : 'quiet' }}" href="{{ route('requests.create', $project->id) }}">Material sifariş et</a>@endif</div>
@can('see-requests')<a class="row" href="{{ route('requests', $project->id) }}"><strong>Material sifarişləri</strong><span class="hint">Sahədən gələn sifarişlər və onların vəziyyəti</span></a>@endcan
@can('see-stock')<a class="row" href="{{ route('stock', $project->id) }}"><strong>Anbar</strong><span class="hint">Qalıq, qəbul və material hərəkəti</span></a>
<a class="row" href="{{ route('transfers', $project->id) }}"><strong>Binalar arası köçürmə</strong><span class="hint">Bir binanın materialı başqasına verilir</span>@if ($transfers)<span class="tag preparing">{{ $transfers }} təsdiq gözləyir</span>@endif</a>@endcan
@if ($approvals)<a class="row" href="{{ route('approvals', $project->id) }}"><strong>Sifarişçinin təsdiqi</strong><span class="hint">Almazdan əvvəl sifarişçinin razı olmalı olduğu materiallar @if ($approvals['waiting'] && $approvals['lacking'])<br>{{ $approvals['waiting'] }} sorğu cavab gözləyir @endif</span>@if ($approvals['lacking'])<span class="tag loss">{{ $approvals['lacking'] }} sorğu hazırlanmalıdır</span>@elseif ($approvals['waiting'])<span class="tag preparing">{{ $approvals['waiting'] }} sorğu cavab gözləyir</span>@endif</a>@endif</section>
@can('see-money')<section id="maliyye"><div class="head"><h2>Maliyyə</h2>@if (auth()->user()->editsMoney() && ! $project->isClosed())<a class="btn {{ $first === 'money' ? '' : 'quiet' }}" href="{{ route('expenses.create', ['layihe' => $project->id]) }}">Xərc yaz</a>@endif</div>
@if ($money)@include('projects.money')@endif
<a class="row" href="{{ route('invoices', ['q' => $project->code]) }}"><strong>İnvoyslar</strong><span class="hint">Təchizatçılardan gələn invoyslar və borclar</span></a>
<a class="row" href="{{ route('expenses', ['q' => $project->code]) }}"><strong>Əlavə xərclər</strong><span class="hint">Nəqliyyat, rabitə, birdəfəlik iş və başqaları</span></a></section>@endcan
@can('see-cabinet')<section><h2>Sifarişçi</h2>
<a class="row" href="{{ route('cabinet.show', $project->id) }}"><strong>Sifarişçinin kabineti</strong><span class="hint">Sifarişçinin gördüyü faiz, fotolar və sənədlər</span></a></section>@endcan
@can('see-contracts')@php($contract = $project->contract)<section><div class="head"><h2>Müqavilə</h2>@if (! $contract && $edits)<a class="btn quiet" href="{{ route('contracts.create', $project->id) }}">Müqavilə yaz</a>@endif</div>
@if ($contract)<a class="row" href="{{ route('contracts.show', $project->id) }}"><strong>{{ $contract->title() }}</strong><span class="hint">{{ $contract->dated_on->format('d.m.Y') }}, işin müddəti {{ $contract->starts_on->format('d.m.Y') }} – {{ $contract->endsOn()->format('d.m.Y') }}</span><b>{{ azn($contract->sum()) }} AZN</b></a>@include('changes.link', ['waiting' => $changes, 'progress' => $progress])@else<p class="empty">Hələ müqavilə yazılmayıb.</p>@endif
@if ($project->tender && auth()->user()->seesTenders())<a class="row" href="{{ route('tenders.show', $project->id) }}"><strong>Tender və qiymət təklifləri</strong><span class="hint">Sifarişçiyə göndərilən versiyalar və tenderin faylları</span></a>@endif</section>@endcan
@php($frozen = $project->hasAgreedEstimates())
<section><div class="head"><h2>Smetalar</h2>@if (! $frozen && auth()->user()->can('import-estimates') && ! $project->isClosed())<a class="btn {{ $first === 'estimate' ? '' : 'quiet' }}" href="{{ route('estimates.create', $project->id) }}">Smeta yüklə</a>@endif</div>
@forelse ($estimates as ['estimate' => $estimate, 'total' => $sum])
<a class="row" href="{{ route('estimates.show', $estimate->id) }}"><strong>Smeta {{ $estimate->number }}</strong><span class="hint">{{ collect([$estimate->dated_on?->format('d.m.Y'), $sum->count.' mövqe', $estimate->vat])->filter()->implode(', ') }}</span>@can('see-sale')<b>{{ azn($sum->sale) }} AZN</b>@endcan</a>
@empty<p class="empty">Bu layihədə hələ smeta yoxdur.</p>@endforelse
@if ($frozen && auth()->user()->can('import-estimates') && ! $project->isClosed())<p class="hint">{{ App\Models\Estimate::NO_MORE }} Smetanı açın və “Yeni versiya” düyməsini basın.</p>@endif</section>
@include('check.section')
<section><div class="head"><h2>Binalar və sahələr</h2>@if ($edits)<a class="btn quiet" href="{{ route('sites.create', $project->id) }}">Bina əlavə et</a>@endif</div>
@php($lateIn = $schedule?->late()->countBy(fn ($work) => $work->task->line->site_id))
@foreach ($sites as ['site' => $site, 'total' => $sum])@php($part = $progress->percentOf($site->id, $sum))<div class="row"><strong><span class="code">{{ $site->code }}</span> {{ $site->name }}</strong><span class="hint">{{ $sum->count }} mövqe{{ $part === null ? '' : ', icra faizi '.qty($part).'%' }}@if ($lateIn?->has($site->id))<br><a class="loss" href="{{ route('schedule', [$project->id, 'bina' => $site->code, 'natamam' => 1]) }}">{{ $lateIn[$site->id] }} iş geri qalır</a>@endif @if ($edits && $site->code !== $site::GENERAL)<br><a href="{{ route('sites.edit', [$project->id, $site->id]) }}" aria-label="{{ $site->code }}: adını dəyiş">Adını dəyiş</a>@endif</span>@can('see-sale')<b>{{ azn($sum->sale) }} AZN</b>@endcan</div>@endforeach</section>
<section><h2>Komanda</h2>
@if (! $project->isClosed())@can('manage-users')<p class="hint">Əməkdaşı layihəyə əlavə etmək üçün onu <a href="{{ route('users') }}">“Əməkdaşlar” bölməsində</a> açın və bu layihəni seçin.</p>
@elsecan('edit-projects')<p class="hint">Əməkdaşları rəhbər və ya administrator “Əməkdaşlar” bölməsində əlavə edir.</p>@endcan @endif
@forelse ($project->members->sortBy('id') as $person)<div class="row"><strong>{{ $person->full_name }}</strong><span class="hint">{{ $person->roleNames() }}</span></div>@empty<p class="empty">Bu layihəyə hələ əməkdaş təyin edilməyib.</p>@endforelse</section>
@can('edit-projects')<div class="actions" style="margin-top:28px">
@if ($project->isClosed())@include('partials.danger', ['bag' => 'ac', 'action' => route('projects.reopen', $project->id), 'text' => 'Layihəni yenidən aç', 'question' => 'Layihənin məlumatlarını yenidən dəyişmək mümkün olacaq. Niyə açırsınız?', 'yes' => 'Bəli, yenidən aç'])
@elseif ($unfinished === null)<a class="btn quiet" href="{{ route('projects.show', [$project->id, 'bagla' => 1]) }}#bagla">Layihəni bağla</a>
@else @include('partials.danger', ['bag' => 'bagla', 'action' => route('projects.close', $project->id), 'text' => 'Layihəni bağla', 'yes' => 'Bəli, layihəni bağla', 'noReason' => true, 'isAsked' => true, 'points' => $unfinished,
  'question' => 'Bağlanmış layihəyə yalnız baxmaq olar: hesabat, sifariş, qəbul, invoys, xərc və tapşırıq yazmaq, hesabatı və maaşı təsdiqləmək mümkün olmayacaq. Borcu ödəmək, sifarişçidən gələn və təchizatçının qaytardığı pulu yazmaq, invoysa və xərcə fayl əlavə etmək isə olar. Lazım olsa, layihəni yenidən açmaq mümkündür.'.(App\Support\Labour\Deals::goOn($project) ? ' Davam edən razılaşmalara son gün kimi bu gün yazılacaq. Layihə yenidən açılsa, bu günü hər razılaşmada özünüz silməli olacaqsınız.' : '').(App\Support\Labour\Deals::goOn($project, isMachine: true) ? ' Ərazidə qalan texnikaya “Getdi” kimi bu gün və indiki saat yazılacaq. Layihə yenidən açılsa və texnika hələ ərazidədirsə, bu günü və saatı onun səhifəsində özünüz silməli olacaqsınız.' : '').($unfinished ? ' Layihədə hələ açıq qalıb:' : '')])@endif</div>@endcan
@else
<p class="empty">Bu layihə üzrə sizə açılmış məlumat hələ yoxdur.</p>
@endcan
@endsection
