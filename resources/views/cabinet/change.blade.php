@extends('layout')
@section('title', "Müqavilə dəyişikliyi № {$change->number}")
@section('content')
{{-- $isOld: another sheet has taken its place. Not if the company has gone back to what was agreed to on this one. --}}
@php([$staff, [$colour, $state], $isAsked, $isOld] = [! auth()->user()->isOutsider(), $view::STATES[$view->state], $people !== null, ! $isLast && ! ($view->state === 'yes' && $view->said->is($sheet))])
@if ($staff)<p class="note">Sifarişçi bu səhifəni belə görür.@can('see-changes') <a href="{{ route('changes.show', $change->id) }}">Əməkdaşların səhifəsi</a>@endcan</p>@endif
{{-- Somebody was quicker, and the form has gone with what was typed into it. --}}
@if (! $answers && filled(old('comment')))<p class="note">Yazdığınız şərh göndərilmədi: “{{ old('comment') }}”</p>@endif
<p class="crumb"><a href="{{ route('cabinet.show', $project->id) }}#deyisiklikler">{{ $project->name }}, müqavilə dəyişiklikləri</a></p>
<div class="head"><div><h1>Müqavilə dəyişikliyi № {{ $change->number }}</h1><p class="hint">{{ $sheet->sent_at->format('d.m.Y') }}. Göndərib: {{ $sheet->sender->full_name }}@if ($sheet->sender->phone), {{ $sheet->sender->phone }}@endif</p></div><span class="tag {{ $isOld ? 'plain' : $colour }}">{{ match (true) { $isOld => 'Köhnə vərəq', $answers => 'Cavabınız gözlənilir', default => $state } }}</span></div>
@if ($isCurrent && $change->status === 'approved')<p class="note success">Bu dəyişiklik {{ $change->decided_at->format('d.m.Y') }} tarixindən qüvvədədir.</p>
@elseif ($isOld)<p class="note">Bu, köhnə vərəqdir: sonra yenisi göndərilib. <a href="{{ route('cabinet.change', [$project->id, $others->first()->id]) }}">Yeni vərəqə baxın</a></p>
@else<p class="note {{ $isAsked && $sheet->answer_by->isBefore(today()) ? 'warning' : '' }}">@switch($view->state)
@case('asked'){{ $answers ? 'Cavabınız' : 'Cavab' }} {{ $sheet->answer_by->format('d.m.Y') }} tarixinə qədər {{ $sheet->answer_by->isBefore(today()) ? 'lazım idi.' : 'lazımdır.' }}@if ($answers) Vərəqi oxuyun və <a href="#cavab">cavab verin</a>.@elseif ($isAsked) {{ $people->isEmpty() ? 'Sizin tərəfdən cavab verən şəxs hələ seçilməyib: bunu şirkətə bildirin.' : 'Cavabı verir: '.$people->pluck('full_name')->implode(', ').'.' }}@endif @break
@case('counting'){{ match ($sheet->answer) { 'yes' => 'Yenidən hesablanır. Rəqəmlər eyni qalarsa, razılığınız qüvvədə qalır. Dəyişərsə, sizə yeni vərəq göndəriləcək.', 'no' => 'Yenidən hesablanır. Yeni razılıq lazım olsa, sizə yeni vərəq göndəriləcək.', default => 'Yenidən hesablanır, ona görə indi cavab lazım deyil. Yeni razılıq lazım olsa, sizə yeni vərəq göndəriləcək.' } }}@break
@case('yes'){{ $isCurrent ? 'Razılıq verilib. İndi qərarı şirkət verir, nəticə burada görünəcək.' : 'Bu vərəqdəki rəqəmlər sonra dəyişib. Razılıq '.($view->said->sent_at ? "{$view->said->answered_at->format('d.m.Y')} tarixində" : 'kağız üzərində')." verilib: {$view->difference()}. İndi qərarı şirkət verir." }}@break
@case('no'){{ $view->said->isLike($sheet) ? 'Razılıq verilməyib.' : "Bu vərəqdəki rəqəmlər sonra dəyişib. Razılıq verilməyib: {$view->difference()}." }} Şirkət dəyişikliyi yenidən hesablayacaq və ya ondan imtina edəcək.@break
@case('approved')Bu vərəqdəki rəqəmlər qüvvəyə minməyib. Dəyişiklik {{ $change->decided_at->format('d.m.Y') }} tarixindən başqa rəqəmlərlə qüvvədədir: {{ $view->difference() }}.@break
@case('refused')Şirkət bu dəyişiklikdən imtina edib. Müqavilə dəyişmir.@break
@case('withdrawn')Şirkət bu dəyişikliyi geri götürüb. Müqavilə dəyişmir, cavab lazım deyil.@break
@endswitch</p>@endif
@if ($sheet->answer || $papers->isNotEmpty())<section style="margin-top:22px"><h2>Cavab</h2>
@foreach (collect($sheet->answer ? [$sheet] : [])->concat($papers) as $said)<p><strong>{{ $said::ANSWERS[$said->answer] }}</strong>@if (! $said->isLike($sheet)): {{ $view::inWords($said->amount, $said->days) }}@endif<br><span class="hint">{{ $said->answeredText() }}</span></p>
@if ($said->comment)<p class="note lines">{{ $said->comment }}</p>@endif
@include('partials.files', ['files' => $said->attachments, 'called' => fn ($file, $at) => "Cavabın sənədi {$at}"])@endforeach</section>@endif
@include('changes.sheet')
@if ($files->isNotEmpty())@php([$photos, $documents] = $files->partition(fn ($file) => $file->mime === 'image/jpeg'))<section style="margin-top:28px"><h2>Foto və sənədlər</h2>
@if ($photos->isNotEmpty())<ul class="album">@foreach ($photos as $photo)<li><a href="{{ route('files.show', $photo->id) }}" target="_blank" rel="noopener"><img src="{{ route('files.tile', $photo->id) }}" alt="Foto {{ $loop->iteration }}" loading="lazy"></a></li>@endforeach</ul>@endif
@include('partials.files', ['files' => $documents, 'called' => fn ($file, $at) => $file->plainTitle($at)])</section>@endif
@if ($answers)<section id="cavab" style="margin-top:28px"><h2>Cavabınız</h2><form method="post" action="{{ route('cabinet.change', [$project->id, $sheet->id]) }}">@csrf
@error('answer')<p class="note error" role="alert">{{ $message }}</p>@enderror
<div class="narrow left" style="margin-bottom:16px">@include('partials.input', ['name' => 'comment', 'label' => 'Şərh', 'textRows' => 3, 'optional' => true, 'hint' => 'Razı deyilsinizsə, səbəbini burada yazın.', 'extra' => ['maxlength' => 1000]])</div>
<p>“Razıyam” düyməsini bassanız, müqavilə yuxarıda yazıldığı kimi dəyişə bilər. Göndərdiyiniz cavabı sonra dəyişmək olmur.</p>
<div class="actions"><button class="btn" name="answer" value="yes">{{ $sheet::ANSWERS['yes'] }}</button><button class="btn bad" name="answer" value="no">{{ $sheet::ANSWERS['no'] }}</button></div></form></section>@endif
@if ($others->isNotEmpty())<section><h2>Bu dəyişiklik üzrə başqa vərəqlər</h2>@foreach ($others as $other)<a class="row" href="{{ route('cabinet.change', [$project->id, $other->id]) }}"><strong>{{ $other->sent_at->format('d.m.Y') }}</strong><span class="hint">{{ $view::inWords($other->amount, $other->days) }}@if ($other->answer)<br>{{ $other->answeredText() }}@endif</span><span class="tag {{ ['yes' => 'active', 'no' => 'loss'][$other->answer] ?? '' }}">{{ match (true) { $other->answer !== null => $other::ANSWERS[$other->answer], $view->state === 'asked' && $change->lastSheet()->is($other) => $state, default => 'Cavabsız qalıb' } }}</span></a>@endforeach</section>@endif
@endsection
