@extends('layout')
@section('title', $approval->name())
@section('content')
@php([$staff, $several] = [! auth()->user()->isOutsider(), $approval->options->count() > 1])
@if ($staff)<p class="note">Sifarişçi bu səhifəni belə görür.@can('see-approvals') <a href="{{ route('approvals.show', $approval->id) }}">Əməkdaşların səhifəsi</a>@endcan</p>@endif
<p class="crumb"><a href="{{ route('cabinet.approvals', $project->id) }}">{{ $project->name }}, materialların təsdiqi</a></p>
<div class="head"><div><h1>{{ $approval->options->first()->name }}</h1><p class="hint">Sorğu № {{ $approval->number }}{{ $approval->version > 1 ? ", versiya {$approval->version}" : '' }}, {{ $approval->sent_at->format('d.m.Y') }}. Göndərib: {{ $approval->sender->full_name }}@if ($approval->sender->phone), {{ $approval->sender->phone }}@endif</p></div>@if ($approval->isWaiting())<span class="tag {{ $project->isClosed() ? 'plain' : 'preparing' }}">{{ $project->isClosed() ? 'Cavab lazım deyil' : 'Cavab gözlənilir' }}</span>@else @include('partials.status', ['status' => $approval->status, 'names' => $approval::STATUSES])@endif</div>
@if ($approval->isWaiting() && $project->isClosed())<p class="note">Layihə bağlanıb, cavab lazım deyil.</p>
@elseif ($approval->isWaiting())<p class="note {{ $approval->isOverdue() ? 'warning' : '' }}">{{ $answers ? 'Cavabınız' : 'Cavab' }} {{ $approval->decide_by->format('d.m.Y') }} tarixinə qədər lazımdır.@if ($approval->effect) Gecikərsə: {{ rtrim($approval->effect, '.') }}.@endif</p>
@elseif ($approval->status === 'cancelled')<p class="note warning">{{ match ($approval->answer) { 'approved' => 'Bu qərar daha qüvvədə deyil: şirkət sorğunu ləğv edib.', null => 'Bu sorğu geri götürülüb, cavab lazım deyil.', default => 'Şirkət bu sorğunu ləğv edib.' } }}</p>
@elseif ($isReplaced)<p class="note">Bu qərar daha qüvvədə deyil: sonra başqası təsdiqlənib.</p>@endif
@if ($approval->answer)<section style="margin-top:22px"><h2>Qərar</h2><p><strong>{{ $approval::STATUSES[$approval->answer] }}{{ $approval->answer === 'approved' ? ": {$approval->name()}" : '' }}</strong><br><span class="hint">{{ $approval->decidedText() }}</span></p>
@if ($approval->comment)<p class="note lines">{{ $approval->comment }}</p>@endif
@include('partials.files', ['files' => $approval->attachments, 'called' => fn ($file, $at) => "İmzalanmış sənəd {$at}"])</section>@endif

@if ($answers)<form method="post" action="{{ route('cabinet.approval', [$project->id, $approval->id]) }}">@csrf
<button class="first" name="answer" value="" tabindex="-1" aria-hidden="true">Cavab</button>@endif
<section style="margin-top:28px"><h2>{{ $several ? ($answers ? 'Məhsullardan birini seçin' : 'Təklif olunan məhsullar') : 'Təklif olunan məhsul' }}</h2>
@error('option')<p class="note error" role="alert">{{ $message }}</p>@enderror
@foreach ($approval->options as $option)<div class="choice @if ($option->is_chosen) chosen @endif" id="variant{{ $option->id }}">
@if ($several && $answers)<label class="check"><input type="radio" name="option" value="{{ $option->id }}" @checked((string) old('option') === (string) $option->id)> <strong>{{ $option->name }}</strong></label>@if ($loop->first)<p class="hint" style="margin-top:0">Bizim təklifimiz</p>@endif
@else<h3>{{ $option->name }} @if ($option->is_chosen && $several)<span class="tag active">Seçilib</span>@endif</h3>@endif
@include('approvals.product', ['prices' => auth()->user()->seesAgreedPrices(), 'called' => fn ($file, $at) => $file->plainTitle($at)])</div>@endforeach</section>
<section style="margin-top:28px"><h2>Harada və nə qədər?</h2>@include('approvals.positions')@include('approvals.already')
@if ($approval->note)<p class="lines">{{ $approval->note }}</p>@endif</section>
@if ($answers)<section style="margin-top:28px"><h2>Qərarınız</h2>
@error('answer')<p class="note error" role="alert">{{ $message }}</p>@enderror
<div class="narrow left" style="margin-bottom:16px">@include('partials.input', ['name' => 'comment', 'label' => 'Şərh', 'textRows' => 3, 'optional' => true, 'hint' => 'Dəyişiklik istəyirsinizsə və ya rədd edirsinizsə, səbəbini burada yazın.', 'extra' => ['maxlength' => 1000]])</div>
<p>Təsdiq etsəniz, yalnız bu məhsul və bu miqdar alınacaq. Göndərdiyiniz cavabı sonra dəyişmək olmur.</p>
<div class="actions">@foreach ($approval::ANSWERS as $answer => $text)<button class="btn {{ ['approved' => '', 'changes' => 'quiet', 'refused' => 'bad'][$answer] }}" name="answer" value="{{ $answer }}">{{ $text }}</button>@endforeach</div></section></form>
@elseif ($approval->isWaiting() && ! $staff && ! $project->isClosed())<p class="hint" style="margin-top:28px">Bu layihədə materialları siz təsdiq etmirsiniz. Cavabı sizin şirkətinizin seçilmiş nümayəndəsi verir.</p>@endif

@if ($versions->isNotEmpty())<section><h2>Bu material üzrə digər versiyalar</h2>@foreach ($versions as $other)<a class="row" href="{{ route('cabinet.approval', [$project->id, $other->id]) }}"><strong>Versiya {{ $other->version }}. {{ $other->name() }}</strong><span class="hint">@include('approvals.when', ['approval' => $other, 'reasons' => false])</span>@include('partials.status', ['status' => $other->status, 'names' => $other::STATUSES])</a>@endforeach</section>@endif
@endsection
