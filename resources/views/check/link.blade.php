@extends('layout')
@section('title', 'Smetada tap')
@section('content')
<div class="narrow"><p class="crumb"><a href="{{ route('gaps.link', [$project->id, $gap->ref]) }}">Başqa mövqe seç</a></p>@php($found = $gap->isFromVisit())<h1>{{ $found ? 'Bu işə daxildir?' : 'Bu, həmin mövqedir?' }}</h1>
<dl class="sums"><div><dt>{{ $found ? 'Baxışda' : 'Cizgidə' }}</dt><dd>{{ $gap->name() }}</dd><span class="hint">{{ $gap->site()->code }} {{ $gap->site()->name }}, {{ $gap->drawn === null ? $gap->sources->first()->said() : qty($gap->drawn)." {$gap->unit()}" }}</span></div>
<div><dt>Smetada</dt><dd>{{ $line->name }}</dd><span class="hint"><span class="code">{{ $line->code() }}</span> {{ $line->hint() }}, {{ qty($line->plan()) }} {{ $line->unit }}</span></div></dl>
@if ($line->site_id !== $gap->site()->id)<p class="note warning">Binalar fərqlidir: {{ $found ? 'baxışda' : 'cizgidə' }} {{ $gap->site()->code }}, smetada {{ $line->site->code }}.</p>@endif
<form method="post" action="{{ route('gaps.link', [$project->id, $gap->ref]) }}">@csrf<input type="hidden" name="version" value="{{ $gap->mark() }}"><input type="hidden" name="movqe" value="{{ $line->ref() }}">
@if ($gap->sources->count() === 1)<input type="hidden" name="ticked[]" value="{{ $gap->sources[0]->id }}">
@else<fieldset class="field @error('ticked') bad @enderror"><legend>Hansı həcmlər?</legend>@foreach ($gap->sources as $source)<label class="check"><input type="checkbox" name="ticked[]" value="{{ $source->id }}" @checked(in_array((string) $source->id, old('ticked', [(string) $source->id])))> <span>{{ $source->said() }}<span class="hint" style="display:block">{{ $source->source() }}</span></span></label>@endforeach
<p class="hint">Başqa mövqeyə aid olanın işarəsini götürün.</p>@error('ticked')<p class="wrong" role="alert">{{ $message }}</p>@enderror</fieldset>@endif

@unless ($found)<p><button class="btn wide" name="way" value="same">Bəli, eyni mövqedir</button></p><p class="hint">Adı cizgidə başqa cür yazılıb. Həcmlər müqayisə olunacaq.</p>@endunless
<p><button class="btn {{ $found ? '' : 'quiet' }} wide" name="way" value="part">{{ $found ? 'Bəli, bu işin tərkibindədir' : 'Bu işin tərkibindədir' }}</button></p><p class="hint">{{ $found ? 'Smetanın qiymətinə' : 'Məsələn: kafel işinin yapışqanı. Qiymətə' }} daxildir, ikinci dəfə xərc yazılmır.</p></form></div>
@endsection
