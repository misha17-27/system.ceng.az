<!doctype html>
<html lang="az">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ $title }}{{ $choice->project ? "_{$choice->project->code}" : '' }}_{{ today()->format('Y-m-d') }}</title>
<link rel="icon" type="image/png" href="{{ versioned('img/icon.png') }}">
<link rel="stylesheet" href="{{ versioned('css/app.css') }}">
</head>
<body>
<main class="sheet land">
<div class="actions noprint">@unless ($isTooLong)<button class="btn" type="button" onclick="print()">Çap et</button>@endunless<a class="btn quiet" href="{{ route($back, $choice->with()) }}">Geri</a></div>
@if ($isTooLong)<p class="note warning">Çap üçün çox uzundur: {{ $table->count }} sətir. Seçimi daraldın və ya hesabatı Excel-də götürün.</p>@else
<p class="hint noprint">PDF almaq üçün çap pəncərəsində printer yerinə “PDF kimi saxla” seçin.</p>
<p class="brand"><img src="{{ versioned('img/logo.png') }}" alt="Caspian Engineering Group" width="146" height="54"></p>
<h1>{{ $title }}</h1>
<p>{{ implode('. ', $report->words()) }}. {{ now()->format('d.m.Y H:i') }}, {{ $choice->user->full_name }}</p>
@include('summary.table', ['rows' => $table->rows(), 'isWhole' => true])

@foreach ($table->remarks as $text)<p class="hint">{{ $text }}</p>@endforeach
@if ($key === 'hesablasma' && $report->whom())<dl class="facts sign"><div><dt>Caspian Engineering Group</dt><dd>&nbsp;</dd></div><div><dt>{{ $report->whom()->name }}</dt><dd>&nbsp;</dd></div></dl>@endif @endif
</main>
</body>
</html>
