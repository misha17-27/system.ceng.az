<!doctype html>
<html lang="az">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Deyisiklik_{{ $project->code }}_{{ $change->number }}</title>
<link rel="icon" type="image/png" href="{{ versioned('img/icon.png') }}">
<link rel="stylesheet" href="{{ versioned('css/app.css') }}">
</head>
<body>
<main class="sheet">
<div class="actions noprint"><button class="btn" type="button" onclick="print()">Çap et</button><a class="btn quiet" href="{{ route('changes.show', $change->id) }}">Geri</a></div>
<p class="hint noprint">PDF almaq üçün çap pəncərəsində printer yerinə “PDF kimi saxla” seçin.</p>
@if ($isDraft)<p class="note warning noprint">Hesab hələ bitməyib, rəqəmlər dəyişə bilər. Sifarişçinin imzalı cavabı sistemə yalnız hesab bitəndən sonra yazılır.</p>@endif
<p class="brand"><img src="{{ versioned('img/logo.png') }}" alt="Caspian Engineering Group" width="146" height="54"></p>
<h1>Müqavilə dəyişikliyi № {{ $change->number }}</h1>
@if (in_array($change->status, ['refused', 'withdrawn'], true))<p><strong>{{ $change->status === 'refused' ? 'Rədd edilib' : 'Geri götürülüb' }}: bu dəyişiklik qüvvədə deyil.</strong></p>
@elseif (! $isCurrent)<p><strong>{{ $sheet->answer === 'no' ? 'Sifarişçi bu vərəqə razılıq verməyib.' : 'Bu, köhnə vərəqdir: rəqəmlər sonra dəyişib.' }}</strong></p>@endif
<dl class="facts"><div><dt>Layihə</dt><dd>{{ $project->title() }}</dd></div><div><dt>Sifarişçi</dt><dd>{{ $contract->customer_name ?? $project->customer->name }}</dd></div>
<div><dt>Müqavilə</dt><dd>№ {{ $contract->number }}, {{ $contract->dated_on->format('d.m.Y') }}</dd></div>
@if ($sheet->sent_at)<div><dt>Göndərilib</dt><dd>{{ $sheet->sent_at->format('d.m.Y') }}</dd></div>@endif
@if ($change->status === 'approved' && $isCurrent)<div><dt>Qüvvədədir</dt><dd>{{ $change->decided_at->format('d.m.Y') }} tarixindən</dd></div>
@elseif ($isCurrent && $sheet->answer_by && $sheet->answer === null)<div><dt>Cavab lazımdır</dt><dd>{{ $sheet->answer_by->format('d.m.Y') }} tarixinə qədər</dd></div>@endif</dl>
@include('changes.sheet', ['rows' => $sheet->lines])
@if ($sheet->answer || $signs)<section><h2>Sifarişçinin cavabı</h2>
@if ($sheet->answer)<p><strong>{{ $sheet::ANSWERS[$sheet->answer] }}</strong><br>{{ $sheet->answeredText() }}</p>@if ($sheet->comment)<p class="lines">{{ $sheet->comment }}</p>@endif @endif
@if ($signs)@if ($sheet->answer)<p>Sifarişçi bu dəyişikliyə razıdır.</p>@else<p>☐ Razıyam</p><p>☐ Razı deyiləm</p>@endif
<dl class="facts sign">@unless ($sheet->answer)<div><dt>Şərh</dt><dd></dd></div>@endunless<div><dt>Ad, soyad, vəzifə</dt><dd></dd></div><div><dt>İmza</dt><dd></dd></div><div><dt>Tarix</dt><dd></dd></div></dl>@endif</section>@endif
@if ($signs)<section><h2>Podratçı</h2><dl class="facts sign"><div><dt>Ad, soyad, vəzifə</dt><dd></dd></div><div><dt>İmza</dt><dd></dd></div><div><dt>Tarix</dt><dd></dd></div></dl></section>@endif
</main>
</body>
</html>
