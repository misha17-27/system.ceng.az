@extends('layout')
@section('title', 'Razılaşma yaz')
@section('content')
<div class="narrow"><p class="crumb">@if ($deal)<a href="{{ route('deals.show', $deal->id) }}">{{ $deal->performer->name }}</a>@else<a href="{{ route('deals', $project->id) }}">Ustalar və texnika</a>@endif</p>
<h1>Haqqı necə hesablanır?</h1>
@if ($deal)<p>{{ $deal->performer->said() }}. {{ Str::ucfirst($deal->days()) }}.</p>@endif
@if ($unwritten->isNotEmpty())<section style="margin:0 0 28px"><h2>Şərtləri hələ yazılmayanlar</h2><p class="hint">Bu adamlar artıq ərazidədir. Şərtini yazmaq istədiyiniz adamın üzərinə basın.</p>
@foreach ($unwritten as $waiting)<a class="row" href="{{ route('deals.edit', $waiting->id) }}"><strong>{{ $waiting->performer->name }}</strong><span class="hint">{{ $waiting->days() }}</span></a>
@endforeach</section>
<h2>Başqa adamla razılaşma</h2>@endif
@foreach (Arr::only(['ayliq' => 'Usta hər ay eyni məbləği alır. Gəlmədiyi günlər çıxılır.', 'gunluk' => 'İşlədiyi hər gün üçün. Briqadada neçə nəfər gəlibsə, o qədər.', 'hecm' => 'Gördüyü iş üçün, məsələn hər 1 m² üçün. Gündəlik hesabat təsdiqlənəndə haqqı özü hesablanır.', 'goture' => 'Bütün işə bir məbləğ, birdəfəlik və ya mərhələlərlə. İş smetada yoxdursa, bunu seçin.'], $ways) as $word => $about)<a class="row" href="{{ $to($word) }}"><strong>{{ App\Models\Deal::KINDS[App\Http\Controllers\DealController::KINDS[$word]] }}</strong><span class="hint">{{ $about }}</span></a>
@endforeach
@unless ($deal)<p class="hint" style="margin-top:18px">Ekskavator, kran və başqa texnika üçün <a href="{{ route('deals.machine', $project->id) }}">“Texnika gəldi”</a> yazısını basın.</p>@endunless</div>
@endsection
