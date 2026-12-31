@extends('layout')
@section('title', 'Nə təsdiq olunmalıdır?')
@section('content')
@php($said = fn (string $section) => old('version') !== null ? in_array($section, (array) old('ticked', []), true) : in_array($section, $ticked, true))
<p class="crumb"><a href="{{ route('approvals', $project->id) }}">Sifarişçinin təsdiqi</a></p>
<h1>Nə təsdiq olunmalıdır?</h1><p class="hint">{{ $project->title() }}</p>
<p>Seçdiyiniz materialları sifarişçi razı olmadan təchizatçıya sifariş etmək olmayacaq. Adətən müqavilədə yazılır.</p>
<form id="qaydalar" method="post" action="{{ route('approvals.rules', $project->id) }}">@csrf @include('partials.mark')
<fieldset @disabled(! $edits)><label class="check"><input type="checkbox" name="whole" value="1" @checked(old('version') !== null ? old('whole') : $whole)> <span><strong>Bütün layihə: alınan hər material</strong> <span class="hint">{{ $sections->sum('lines') }} mövqe</span></span></label>
@if ($sections->isNotEmpty() || $gone->isNotEmpty())<h2 style="margin-top:18px">Yoxsa yalnız bu bölmələr</h2>
@foreach ($sections as $row)<label class="check"><input type="checkbox" name="ticked[]" value="{{ $row->section }}" @checked($said($row->section))> <span>{{ $row->section }} <span class="hint">{{ $row->lines }} mövqe</span></span></label>@endforeach
@foreach ($gone as $section)<label class="check"><input type="checkbox" name="ticked[]" value="{{ $section }}" @checked($said($section))> <span>{{ $section }} <span class="tag loss plain">material yoxdur</span></span></label>@endforeach
<p class="hint">Smetada olmayan material yalnız aid edildiyi mövqenin bölməsinə düşür. Heç bir mövqeyə aid deyilsə, onu aşağıda ayrıca əlavə edin.</p>@endif</fieldset>
@if ($edits)<button class="btn" style="margin-top:14px">Yadda saxla</button>@endif</form>

<section id="movqeler"><div class="head"><h2>Ayrı-ayrı mövqelər</h2>@if ($edits)<a class="btn quiet" href="{{ route('approvals.rule', $project->id) }}">Mövqe əlavə et</a>@endif</div>
@include('partials.said', ['at' => 'movqeler'])
@forelse ($positions as $rule)@php($item = $rule->item())<div class="row"><strong><span class="code">{{ $item->code() }}</span> {{ $item->name }}</strong><span class="hint">{{ $item->hint() }}@if ($item instanceof App\Models\EstimateLine && $item->isRemoved())<br><span class="loss">smetada artıq yoxdur</span>@endif</span>
@if ($edits)<form method="post" action="{{ route('approvals.rule.drop', [$project->id, $rule->id]) }}">@csrf @method('delete')<button class="btn quiet" aria-label="{{ $item->name }}: siyahıdan çıxar">Çıxar</button></form>@endif</div>
@empty<p class="empty">Ayrıca mövqe seçilməyib.</p>@endforelse</section>

<section id="numayende"><h2>Sifarişçi tərəfdən kim cavab verir?</h2>
@if ($people->isEmpty())<p class="empty">Bu layihəyə sifarişçinin hesabı bağlanmayıb. “Əməkdaşlar” bölməsində “Sifarişçi” rolu ilə hesab yaradılmalı və bu layihə seçilməlidir. Hesab yoxdursa, cavabı kağız üzərində alıb sistemə yazmaq olar.</p>
@can('manage-users')<p><a class="btn quiet" href="{{ route('users.create') }}">Hesab yarat</a></p>@else<p>Hesabı şirkət rəhbəri və ya administrator yarada bilər: ona deyin.</p>@endcan
@else<p>İşarələnməyən şəxs sorğuları görür, amma cavab verə bilmir. İkinci işarəni sifarişçinin adından müqavilə üzrə qərar verən şəxsə qoyun.</p>
{{-- One form with the sections above: whichever of the two buttons is pressed, no tick is lost. --}}
<input type="hidden" name="named" value="1" form="qaydalar"><fieldset @disabled(! $edits)>
@foreach ($people as $person)<fieldset class="also"><legend>{{ $person->full_name }} <span class="hint">{{ $person->phone }}</span></legend>
@foreach (['people' => 'Material təsdiq edə bilər', 'agreed' => 'Qiymət və müddət dəyişikliyinə razılıq verə bilər'] as $field => $text)<label class="check"><input type="checkbox" name="{{ $field }}[]" value="{{ $person->id }}" form="qaydalar" @checked(old('version') !== null ? in_array((string) $person->id, (array) old($field, []), true) : in_array($person->id, $chosen[$field], true))> <span>{{ $text }}</span></label>@endforeach</fieldset>@endforeach</fieldset>
@if ($edits)<button class="btn quiet" style="margin-top:14px" form="qaydalar">Yadda saxla</button>@endif @endif</section>
@endsection
