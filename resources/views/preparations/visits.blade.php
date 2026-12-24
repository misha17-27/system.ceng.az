@include('partials.said', ['at' => 'baxis'])
@foreach ($visits as $visit)<a class="row" href="{{ route('visits.show', $visit->id) }}"><strong>{{ $visit->title() }}</strong><span class="hint">{{ Str::limit($visit->participants, 120) }}<br>{{ Str::limit($visit->state, 160) }}</span>@if ($visit->attachments_count)<b>{{ $visit->attachments_count }} foto</b>@endif</a>
@endforeach
@if ($visits->isEmpty())<p class="empty">Hələ baxış yazılmayıb.{{ $notes ? ' Obyektə gedəndə vəziyyəti, giriş məhdudiyyətlərini və ölçüləri burada yazın, fotoları əlavə edin.' : '' }}</p>@endif
