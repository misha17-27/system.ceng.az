{{-- What this person has to decide about, see App\Support\Control\Waiting. $waiting: rows by the name of their kind --}}
<section id="tesdiq" style="margin-top:20px"><h2>Sizin təsdiqinizi gözləyir</h2>
@foreach ($waiting as $kind => $found)<div><h3 style="margin:18px 0 8px;color:var(--navy);font-size:1.05rem">{{ $kind }}: {{ $found->total }}</h3>
@foreach ($found->rows as $row)<a class="row" href="{{ $row->url }}"><strong>{{ $row->title }}</strong><span class="hint">{{ $row->hint }}</span></a>
@endforeach
@if ($found->total > $found->rows->count())<p class="hint">Cəmi {{ $found->total }}, burada ilk {{ $found->rows->count() }}-si göstərilir. Qərar verdikcə qalanları da görünəcək.</p>@endif</div>
@endforeach</section>
