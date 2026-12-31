@extends('layout')
@section('title', $approval->title())
@section('content')
@php([$inside, $holds] = [$approval->isInside(), (bool) $use?->agreed->isPositive()])
@php($cancels = $sends && ($isLast || $holds) && ! $inside && $approval->status !== 'cancelled')
<p class="crumb"><a href="{{ route('approvals', $project->id) }}">Sifarişçinin təsdiqi</a></p>
<div class="head"><div><h1>{{ $approval->title() }}</h1><p class="hint"><a href="{{ route('projects.show', $project->id) }}">{{ $project->title() }}</a>. Yazıb: {{ $approval->user->full_name }}</p></div>@include('partials.status', ['status' => $approval->status, 'names' => $approval::STATUSES])</div>
@foreach (['files', 'lines'] as $key)@error($key)<p class="note error" role="alert">{{ $message }}</p>@enderror @endforeach
@if (! $cancels && $errors->getBag('legv')->any())<p class="note error" role="alert">{{ $errors->getBag('legv')->first() }}</p>@endif
@if ($approval->return_reason)<p class="note warning">Düzəlişə qaytarılıb: {{ $approval->return_reason }}</p>@endif
@if ($approval->status === 'cancelled')<p class="note warning">Ləğv edilib. Səbəb: {{ $approval->cancel_reason }}</p>@endif
@unless ($isLast)<p class="note">{{ $holds ? 'Yeni versiya var, amma bu təsdiq hələ qüvvədədir.' : 'Bu, köhnə versiyadır.' }} <a href="{{ route('approvals.show', $versions->first()->id) }}">Son versiyaya bax</a></p>@endunless
@if ($approval->status === 'check' && ! $sends && ! $project->isClosed())<p class="note">Layihə rəhbəri yoxlayır. O, sorğunu sifarişçiyə göndərəcək və ya sizə qaytaracaq.</p>@endif
@if ($approval->isWaiting() && $project->isClosed())<p class="note">Layihə bağlanıb, cavab artıq gözlənilmir.</p>
@elseif ($approval->isWaiting())<p class="note {{ $approval->isOverdue() ? 'warning' : '' }}">{{ $approval->isOverdue() ? 'Cavab vaxtında gəlməyib. ' : '' }}{{ $approval->seen_at ? "Sifarişçi sorğuya baxıb: {$approval->viewer->full_name}, {$approval->seen_at->format('d.m.Y H:i')}." : 'Sifarişçi sorğunu hələ açmayıb.' }}
@if ($people->isEmpty())<br>Sistemdə cavab verə bilən şəxs yoxdur.@if ($sends) <a href="{{ route('approvals.rules', $project->id) }}#numayende">Şəxsi seçin</a> və ya cavabı kağız üzərində alın.@endif
@else<br>Cavab verə bilər: {{ $people->map(fn ($person) => $person->phone ? "{$person->full_name} ({$person->phone})" : $person->full_name)->implode(', ') }}.@endif</p>@endif

@if ($approval->answer)<section style="margin-top:22px"><h2>Sifarişçinin qərarı</h2><p><strong>{{ $approval::STATUSES[$approval->answer] }}{{ $approval->answer === 'approved' ? ": {$approval->name()}" : '' }}</strong><br><span class="hint">{{ $approval->decidedText() }}@if ($approval->isOnPaper()). Sistemə yazıb: {{ $approval->decider->full_name }}@endif</span></p>
@if ($approval->comment)<p class="note lines">{{ $approval->comment }}</p>@endif
@include('partials.files', ['files' => $approval->attachments])
@if ($holds)<dl class="sums small">@foreach (['Təsdiqlənib' => $use->agreed, 'Alınıb' => $use->bought, 'Yoldadır' => $use->coming, 'Almaq olar' => Brick\Math\BigDecimal::max($use->left, 0)] as $name => $count)<div><dt>{{ $name }}</dt><dd>{{ qty($count) }} {{ $approval->unit() }}</dd></div>@endforeach</dl>@endif</section>@endif
@include('changes.way', ['text' => 'Buna görə müqavilənin qiyməti, həcmi və ya müddəti dəyişirsə, dəyişiklik sorğusu açın.'])

<section id="mehsul" style="margin-top:28px"><h2>{{ $approval->options->count() > 1 ? 'Məhsullar: sifarişçi birini seçir' : 'Məhsul' }}</h2>
@include('partials.said', ['at' => 'mehsul'])
@foreach ($approval->options as $option)@php($wrong = collect($errors->getBag("variant{$option->id}")->all())->unique())<section class="choice @if ($option->is_chosen) chosen @endif" id="variant{{ $option->id }}">
@include('partials.said', ['at' => "variant{$option->id}"])
<h3>{{ $option->name }} @if ($option->is_chosen)<span class="tag active">Seçilən variant</span>@elseif ($approval->options->count() > 1)<span class="tag">{{ $loop->first ? 'Bizim təklifimiz' : 'Variant '.$loop->iteration }}</span>@endif</h3>
@include('approvals.product')
@if ($edits)@if ($option->attachments->count() < $option::FILES)<form method="post" action="{{ route('approvals.attach', [$approval->id, $option->id]) }}" enctype="multipart/form-data">@csrf
<div class="field @if ($wrong->isNotEmpty()) bad @endif"><label for="files{{ $option->id }}">Foto və ya sənəd</label><input id="files{{ $option->id }}" type="file" name="files[]" multiple required accept=".jpg,.jpeg,.png,.pdf,.docx,.xlsx,.dwg"><div class="hint">Foto, texniki pasport, sertifikat. Hər biri ən çox 10 MB. Sifarişçi faylın içini görəcək, adını yox: alış qiyməti yazılan sənədi qoymayın.</div>
@foreach ($wrong as $message)<p class="wrong" role="alert">{{ $message }}</p>@endforeach</div><button class="btn quiet">Fayl əlavə et</button></form>@endif
@if (! $loop->first)<div class="actions" style="margin-top:12px"><a class="btn quiet" href="{{ route('approvals.option.edit', [$approval->id, $option->id]) }}">Bu variantı düzəlt</a>@include('partials.danger', ['bag' => "sil{$option->id}", 'mark' => $version, 'action' => route('approvals.option.edit', [$approval->id, $option->id]), 'text' => 'Variantı sil', 'question' => 'Variant faylları ilə birlikdə silinəcək.', 'yes' => 'Bəli, sil', 'deletes' => true])</div>@endif @endif
</section>@endforeach
@if ($edits && $approval->options->count() < $approval::OPTIONS)<p><a class="btn quiet" href="{{ route('approvals.option', $approval->id) }}">Başqa variant təklif et</a></p>@endif</section>

<section><h2>Harada və nə qədər?</h2>@include('approvals.positions', ['marksGone' => true])@include('approvals.already')
@if ($need)<p class="note warning">İş qrafikinə görə cavab {{ $need->decideBy()->isBefore(today()) ? "{$need->decideBy()->format('d.m.Y')} tarixində lazım idi" : "ən gec {$need->decideBy()->format('d.m.Y')} tarixində lazımdır" }}: “{{ $need->work->task->titleBeside($need->item()->site_id) }}” işi üçün material {{ $need->neededOn()->format('d.m.Y') }} tarixinə sahədə olmalıdır.</p>@endif
<dl class="facts" style="margin-top:16px"><div><dt>Cavab lazımdır</dt><dd class="{{ $approval->isOverdue() && ! $project->isClosed() ? 'loss' : '' }}">{{ $approval->decide_by->format('d.m.Y') }} tarixinə qədər</dd></div>
@if ($approval->effect)<div><dt>Cavab gecikərsə</dt><dd>{{ $approval->effect }}</dd></div>@endif
@if ($approval->note)<div><dt>Qeyd</dt><dd class="lines">{{ $approval->note }}</dd></div>@endif
@if ($approval->sent_at)<div><dt>Göndərilib</dt><dd>{{ $approval->sender->full_name }}, {{ $approval->sent_at->format('d.m.Y H:i') }}</dd></div>@endif</dl></section>

@if ($versions->count() > 1)<section><h2>Bütün versiyalar</h2>@foreach ($versions as $other)@continue($other->is($approval))<a class="row" href="{{ route('approvals.show', $other->id) }}"><strong>Versiya {{ $other->version }}. {{ $other->name() }}</strong><span class="hint">@include('approvals.when', ['approval' => $other])</span>@include('partials.status', ['status' => $other->status, 'names' => $other::STATUSES])</a>@endforeach</section>@endif

@if ($edits && $sends)<p class="note" style="margin-top:28px">Göndərməzdən əvvəl faylları açıb baxın: orada alış qiyməti görünməməlidir. Göndəriləndən sonra sorğunu dəyişmək olmur.</p>@endif
<div class="actions" style="margin-top:28px">
@if ($edits && $sends)<form method="post" action="{{ route('approvals.send', $approval->id) }}">@csrf<input type="hidden" name="version" value="{{ $version }}"><button class="btn">Sifarişçiyə göndər</button></form>
@elseif ($edits)<form method="post" action="{{ route('approvals.check', $approval->id) }}">@csrf<button class="btn">Yoxlamaya ver</button></form>
@elseif ($renews && $isLast && ! $inside && ! $approval->isWaiting())<form method="post" action="{{ route('approvals.renew', $approval->id) }}">@csrf<button class="btn {{ $approval->status === 'approved' ? 'quiet' : '' }}">Yeni versiya hazırla</button></form>@endif
@if ($edits)<a class="btn quiet" href="{{ route('approvals.edit', $approval->id) }}">Düzəliş et</a>@endif
@if ($edits || ! $inside)<a class="btn quiet" href="{{ route('approvals.print', $approval->id) }}">Çap üçün</a>@endif
@if ($approval->status === 'check' && $sends)@include('partials.danger', ['bag' => 'geri', 'action' => route('approvals.back', $approval->id), 'text' => 'Düzəlişə qaytar', 'question' => 'Nəyi düzəltmək lazımdır?', 'yes' => 'Qaytar'])@endif
@if ($edits)@include('partials.danger', ['bag' => 'sil', 'action' => route('approvals.drop', [$project->id, $approval->id]), 'mark' => $version, 'text' => 'Qaralamanı sil', 'question' => $approval->version > 1 ? 'Bu versiya faylları ilə birlikdə silinəcək. Əvvəlki versiyalar qalır.' : 'Sorğu faylları ilə birlikdə silinəcək.', 'yes' => 'Bəli, sil', 'deletes' => true])@endif
@if ($approval->isWaiting() && $sends)@include('approvals.paper')@endif
@if ($cancels)@include('partials.danger', ['bag' => 'legv', 'mark' => $approval->status, 'action' => route('approvals.cancel', $approval->id), 'text' => $approval->isWaiting() ? 'Sorğunu geri götür' : 'Ləğv et', 'question' => $approval->status === 'approved' ? 'Təsdiq ləğv ediləndən sonra bu materialı almaq olmayacaq. Əvvəl verilmiş sifarişlər qalır.' : 'Sorğu tarixçədə qalacaq.', 'yes' => 'Bəli, ləğv et'])@endif
</div>
@endsection
