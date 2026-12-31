{{-- What waits for whoever looks, see App\Support\Labour\Undone. Whoever can do nothing about it does not find it here, and in a closed project nobody can. --}}
@php($mine = $open ? $undone->filter(fn (App\Support\Labour\Undone $one) => $one->isFor($user)) : collect())
@if ($mine->isNotEmpty())<section id="ne-etmeli" style="margin-bottom:24px"><h2>Nə etmək lazımdır</h2>
@foreach ($mine->groupBy('kind') as $kind => $some)<div><h3 style="margin:18px 0 0;color:var(--navy);font-size:1.05rem">{{ App\Support\Labour\Undone::KINDS[$kind] }}: {{ $some->count() }}</h3><p class="hint" style="margin:0 0 8px">{{ App\Support\Labour\Undone::advice($kind, $user) }}</p>
@foreach ($some->take(3) as $one)<a class="row" href="{{ $one->url($user) }}"><strong>{{ $one->name }}</strong><span class="hint">{{ $one->hint }}</span></a>
@endforeach
@if ($some->count() > 3)<details class="more"><summary class="btn quiet">Daha {{ $some->count() - 3 }}</summary>
@foreach ($some->skip(3) as $one)<a class="row" href="{{ $one->url($user) }}"><strong>{{ $one->name }}</strong><span class="hint">{{ $one->hint }}</span></a>
@endforeach</details>@endif</div>
@endforeach</section>@endif
