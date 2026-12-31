{{-- What does not follow by itself once the request is in force, see App\Support\Change\Aftermath. $aftermath: rows by the name of their kind --}}
@if ($aftermath->isNotEmpty())<section id="yoxlayin" style="margin:22px 0 40px"><h2>Yoxlayın</h2><p>Dəyişiklik qüvvədədir, amma bunlar hələ əvvəlki kimidir. Sətrə basın: lazım olan səhifə açılacaq.</p>
@foreach ($aftermath as $kind => $found)<div><h3 style="margin:18px 0 8px;color:var(--navy);font-size:1.05rem">{{ $kind }}: {{ $found->total }}</h3>
@foreach ($found->rows as $row)<a class="row" href="{{ $row->url }}"><strong>{{ $row->title }}</strong><span class="hint">{{ $row->hint }}</span></a>
@endforeach
@if ($found->total > $found->rows->count())<p class="hint">Cəmi {{ $found->total }}, burada ilk {{ $found->rows->count() }}-si göstərilir. Düzəldikcə qalanları da görünəcək.</p>@endif</div>
@endforeach</section>@endif
