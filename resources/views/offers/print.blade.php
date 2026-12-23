@php($offer = $sheet->offer)
<!doctype html>
<html lang="az">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Teklif_{{ $offer->project->code }}_v{{ $offer->version }}</title>
<link rel="icon" type="image/png" href="{{ asset('img/icon.png') }}">
<link rel="stylesheet" href="{{ asset('css/app.css') }}?v={{ filemtime(public_path('css/app.css')) }}">
</head>
<body>
<main class="sheet">
<div class="actions noprint"><button class="btn" type="button" onclick="print()">Çap et</button><a class="btn quiet" href="{{ route('offers.show', $offer->id) }}">Geri</a></div>
<p class="hint noprint">PDF almaq üçün çap pəncərəsində printer yerinə “PDF kimi saxla” seçin.</p>
<p class="brand"><img src="{{ asset('img/logo.png') }}" alt="Caspian Engineering Group" width="146" height="54"></p>
<h1>Qiymət təklifi</h1>
<dl class="facts">@foreach ($sheet->facts() as $name => $value)<div><dt>{{ $name }}</dt><dd>{{ $value }}</dd></div>@endforeach</dl>
@foreach ($sheet->estimates() as $part)<section><h2>Smeta {{ $part->estimate->number }}, {{ $part->estimate->vat }}</h2>
@foreach ($part->sites as $place)<h3><span class="code">{{ $place->site->code }}</span> {{ $place->site->name }}</h3>
<table class="grid"><thead><tr><th>Kod</th><th>Ad</th><th class="n">Miqdar</th><th class="n">Qiymət, AZN</th><th class="n">Məbləğ, AZN</th></tr></thead><tbody>
@foreach ($place->sections as $section)@foreach ($section->lines as $line)<tr><td class="code">{{ $line->code() }}</td><td class="what"><strong>{{ $line->name }}</strong><span class="hint">{{ $line->spec }}</span></td><td class="n" data-l="Miqdar">{{ qty($line->quantity) }} {{ $line->unit }}</td><td class="n" data-l="Qiymət, AZN">{{ price($line->sale_price) }}</td><td class="n" data-l="Məbləğ, AZN">{{ azn($line->saleTotal()) }}</td></tr>
@endforeach<tr class="sub"><td></td><td colspan="3">{{ $section->name }}, cəmi</td><td class="n" data-l="Cəmi, AZN">{{ azn($section->total) }}</td></tr>
@endforeach<tr class="sub"><td></td><td colspan="3">{{ $place->site->code }}, cəmi</td><td class="n" data-l="Cəmi, AZN">{{ azn($place->total) }}</td></tr></tbody></table>
@endforeach
@if ($part->sites->count() > 1)<p class="whole">Smeta {{ $part->estimate->number }}, cəmi: {{ azn($part->total) }} AZN</p>@endif</section>
@endforeach
<p class="whole last">Yekun: {{ azn($offer->amount) }} AZN</p>
</main>
</body>
</html>
