@extends('layout')
@section('title', $role->label().' üçün təlimat')
@section('content')
@if (! $isOwn)<p class="crumb"><a href="{{ route('guide') }}">Təlimat</a></p>
@elseif ($own->count() > 1)<nav class="tabs" aria-label="Rollarım">@foreach ($own as $mine)<a href="{{ route('guide', $mine->guide()) }}" @if ($mine === $role) aria-current="page" @endif>{{ $mine->label() }}</a>@endforeach</nav>
@endif
<div class="head"><h1>{{ $role->label() }} üçün təlimat</h1><a class="btn quiet" href="{{ route('guide.pdf', $role->guide()) }}">Çap üçün PDF</a></div>
<nav class="toc" aria-labelledby="bolmeler"><h2 id="bolmeler">Bu təlimatda</h2>
@foreach ($guide->tasks as $place => $task)<a href="#{{ $place }}">{{ $task }}</a>
@endforeach
@if ($helpers->isNotEmpty())<a href="#komek">Kömək lazımdırsa</a>@endif

@if ($others->isNotEmpty())<a href="#emekdaslar">Əməkdaşlar üçün təlimatlar</a>@endif
</nav>
{{-- The same text as on paper, see App\Support\Guide. --}}
<p class="hint">Şəkli böyütmək üçün üzərinə basın.</p>
<div class="guide">{{ $guide->text }}
@if ($helpers->isNotEmpty())<section class="task plain"><h2 id="komek">Kömək lazımdırsa</h2>
<p>{{ auth()->user()->isOutsider() ? 'Layihə rəhbərinə zəng edin:' : 'Zəng edin:' }}</p>
{{-- Telephones of the staff stay inside. --}}
<ul>@foreach ($helpers as $person)<li><b>{{ $person->full_name }}</b>@if (! auth()->user()->isOutsider()) ({{ $person->roleNames() }})@if ($person->phone), <a href="tel:{{ preg_replace('/[^0-9+]/', '', $person->phone) }}">{{ $person->phone }}</a>@endif @endif</li>@endforeach</ul>
<p>Zəng edəndə deyin: hansı layihə, hansı səhifə və ekranda nə yazılıb.</p></section>@endif</div>
@if ($others->isNotEmpty())<section id="emekdaslar"><h2>Əməkdaşlar üçün təlimatlar</h2>
<p>Hər əməkdaş menyuda öz təlimatını görür. Çap etmək üçün təlimatı açın və «Çap üçün PDF» düyməsini basın.</p>
@foreach ($others as $other)<a class="row" href="{{ route('guide', $other->guide()) }}"><strong>{{ $other->label() }}</strong></a>
@endforeach</section>@endif
@endsection
