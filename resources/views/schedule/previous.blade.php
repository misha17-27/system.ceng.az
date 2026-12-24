@extends('layout')
@section('title', 'Əvvəlki iş')
@section('content')
<p class="crumb"><a href="{{ route('schedule.show', $task->id) }}">{{ $task->title }}</a></p>
<h1>Əvvəlki iş</h1><p>“{{ $task->title }}” hansı iş bitəndən sonra başlaya bilər? Onu seçin.</p>
<form class="filter one" method="get" role="search"><input name="q" value="{{ $query }}" placeholder="Ad və ya kod" aria-label="Axtarış"><button class="btn quiet">Axtar</button></form>
@foreach ($found as $other)<div class="row"><strong><span class="code">{{ $other->line->code() }}</span> {{ $other->title }}</strong><span class="hint">{{ $other::days($other->wanted('starts_on'), $other->wanted('ends_on')) }}</span>
<form method="post" action="{{ route('schedule.previous', $task->id) }}">@csrf<input type="hidden" name="previous" value="{{ $other->id }}"><button class="btn quiet">Seç</button></form></div>
@endforeach
@if ($found->isEmpty())<p class="empty">{{ $query === '' ? 'Seçmək üçün başqa iş yoxdur. Əvvəlcə onu qrafikə əlavə edin.' : 'Uyğun iş tapılmadı. Başqa söz yazın.' }}</p>
@elseif ($total > $found->count())<p class="hint">{{ $total }} işdən ilk {{ $found->count() }}-si göstərilir. Tapmaq üçün adını yazın.</p>@endif
@endsection
