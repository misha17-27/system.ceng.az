@extends('layout')
@section('title', 'Təhvil və bağlanış')
@section('content')
<p class="crumb"><a href="{{ route('projects.show', $project->id) }}">{{ $project->title() }}</a></p>
<div class="head"><h1>Təhvil və bağlanış</h1><span class="tag {{ $project->status }}">{{ $project::STATUSES[$project->status] }}</span></div>
@if (in_array($project->status, ['handed', 'closed'], true))<dl class="sums small"><div><dt>Təhvil günü</dt><dd>{{ $project->handed_on?->format('d.m.Y') ?? ($project->isClosed() ? 'təhvil verilməyib və ya günü yazılmayıb' : 'günü yazılmayıb') }}</dd></div>
@if ($project->isClosed())<div><dt>Bağlanma günü</dt><dd>{{ $project->closed_on?->format('d.m.Y') ?? 'günü yazılmayıb' }}</dd></div>@endif</dl>@endif
@if ($project->isClosed())<p>Bağlanmış layihəyə yalnız baxmaq olar. Borcu ödəmək, sifarişçidən gələn və ona qaytarılan, həmçinin təchizatçının qaytardığı pulu yazmaq mümkündür.</p>
@include('partials.danger', ['bag' => 'ac', 'action' => route('projects.reopen', $project->id), 'text' => 'Layihəni yenidən aç', 'question' => 'Layihənin məlumatlarını yenidən dəyişmək mümkün olacaq. Niyə açırsınız?', 'yes' => 'Bəli, yenidən aç'])
@else
@if ($left->isNothing())<p class="empty">Açıq iş qalmayıb.</p>@endif
@if ($left->open)<section><h2>Bitməyib</h2><p class="hint">Layihə bağlanandan sonra bunları bitirmək olmayacaq.</p>
@foreach ($left->open as $row)@php($tag = $row->url ? 'a' : 'div')<{{ $tag }} class="row" @if ($row->url) href="{{ $row->url }}" @endif><strong>{{ $row->name }}</strong>@if ($row->hint)<span class="hint">{{ $row->hint }}</span>@endif<b>{{ $row->count }}</b></{{ $tag }}>@endforeach</section>@endif
@if ($left->owed)<section><h2>Ödənilməyib</h2><p class="hint">Bunları layihə bağlanandan sonra da ödəmək olar. Ödənilənə qədər layihəni “Təhvil verilib” vəziyyətində saxlamaq daha yaxşıdır.</p>
@foreach ($left->owed as $row)@php($tag = $row->url ? 'a' : 'div')<{{ $tag }} class="row" @if ($row->url) href="{{ $row->url }}" @endif><strong>{{ $row->name }}</strong><b>{{ $row->isSeen ? azn($row->sum).' AZN' : 'var' }}</b></{{ $tag }}>@endforeach</section>@endif
@php($isHanded = $project->status === 'handed')
@if (! $isHanded || $project->handed_on === null)<section><h2>{{ $isHanded ? 'Təhvil gününü yazın' : 'Obyekti təhvil verin' }}</h2>
<form class="narrow left" method="post" action="{{ route('projects.finish', $project->id) }}" enctype="multipart/form-data">@csrf
@include('partials.input', ['name' => 'handed_on', 'label' => 'Təhvil günü', 'type' => 'date', 'value' => today()->format('Y-m-d'), 'extra' => ['max' => today()->format('Y-m-d')]])
@include('partials.input', ['name' => 'file', 'label' => 'Təhvil aktı', 'type' => 'file', 'optional' => true, 'hint' => 'JPG, PNG və ya PDF, ən çox 10 MB. Siz açana qədər sifarişçi onu görmür.', 'extra' => ['accept' => 'image/jpeg,image/png,application/pdf']])
<button class="btn">{{ $isHanded ? 'Yadda saxla' : 'Təhvil verildi' }}</button></form></section>@endif
{{-- What the closing does by itself is said before it: a last day is taken back one by one afterwards. --}}
<p class="hint">Bağlanmış layihəyə yalnız baxmaq olar: hesabat, sifariş, qəbul, invoys, xərc və tapşırıq yazmaq, hesabatı və maaşı təsdiqləmək mümkün olmayacaq. Borcu ödəmək, sifarişçidən gələn, ona qaytarılan və təchizatçının qaytardığı pulu yazmaq, invoysa və xərcə fayl əlavə etmək isə olar. Lazım olsa, layihəni yenidən açmaq mümkündür.@if (App\Support\Labour\Deals::goOn($project)) Davam edən razılaşmalara son gün kimi bu gün yazılacaq. Layihə yenidən açılsa, bu günü hər razılaşmada özünüz silməli olacaqsınız.@endif @if (App\Support\Labour\Deals::goOn($project, isMachine: true)) Ərazidə qalan texnikaya “Getdi” kimi bu gün və indiki saat yazılacaq. Layihə yenidən açılsa və texnika hələ ərazidədirsə, bu günü və saatı onun səhifəsində özünüz silməli olacaqsınız.@endif</p>
<section class="actions">
@if ($isHanded)<form method="post" action="{{ route('projects.close', $project->id) }}">@csrf<input type="hidden" name="version" value="{{ $left->mark() }}"><button class="btn {{ $project->handed_on ? '' : 'quiet' }}">Layihəni bağla</button></form>
@else @include('partials.danger', ['bag' => 'bagla', 'action' => route('projects.close', $project->id), 'mark' => $left->mark(), 'text' => 'Layihəni bağla', 'question' => 'Obyekt təhvil verilməyib. İş dayandırılıb və layihə belə bağlansın?', 'yes' => 'Bəli, layihəni bağla', 'noReason' => true])@endif
@if ($isHanded)@include('partials.danger', ['bag' => 'geri', 'action' => route('projects.unhand', $project->id), 'text' => 'Təhvili geri al', 'question' => 'Layihə yenidən “İcrada” olacaq, təhvil günü silinəcək. Niyə geri alırsınız?', 'yes' => 'Bəli, geri al'])@endif</section>
@endif
@endsection
