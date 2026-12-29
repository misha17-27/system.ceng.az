<!doctype html>
<html lang="az">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Tesdiq_{{ $project->code }}_{{ $approval->number }}_v{{ $approval->version }}</title>
<link rel="icon" type="image/png" href="{{ versioned('img/icon.png') }}">
<link rel="stylesheet" href="{{ versioned('css/app.css') }}">
</head>
<body>
<main class="sheet">
<div class="actions noprint"><button class="btn" type="button" onclick="print()">Çap et</button><a class="btn quiet" href="{{ route('approvals.show', $approval->id) }}">Geri</a></div>
<p class="hint noprint">PDF almaq üçün çap pəncərəsində printer yerinə “PDF kimi saxla” seçin.</p>
@if ($approval->isInside())<p class="note warning noprint">Bu sorğu hələ göndərilməyib və dəyişə bilər. İmzalanmış cavab sistemə yalnız sorğu sifarişçiyə göndəriləndən sonra yazılır.</p>@endif
@if (! $prices && $approval->options->contains(fn ($option) => $option->price !== null))<p class="note warning noprint">Bu sorğuda sifarişçi ilə razılaşdırılan qiymət var. Siz onu görmürsünüz və bu vərəqdə də yoxdur. İmza üçün vərəqi layihə rəhbəri çap etməlidir.</p>@endif
<p class="brand"><img src="{{ versioned('img/logo.png') }}" alt="Caspian Engineering Group" width="146" height="54"></p>
<h1>Materialın təsdiqi, sorğu № {{ $approval->number }}{{ $approval->version > 1 ? ", versiya {$approval->version}" : '' }}</h1>
@if ($approval->status === 'cancelled')<p><strong>Ləğv edilib: bu sorğu artıq qüvvədə deyil.</strong></p>
@elseif ($isReplaced)<p><strong>Bu təsdiq artıq qüvvədə deyil: sifarişçi sonra başqasını təsdiqləyib.</strong></p>
@elseif ($approval->isWaiting() && $project->isClosed())<p><strong>Layihə bağlanıb: cavab lazım deyil.</strong></p>@endif
<dl class="facts"><div><dt>Layihə</dt><dd>{{ $project->title() }}</dd></div><div><dt>Sifarişçi</dt><dd>{{ $project->customer->name }}</dd></div>
@if (auth()->user()->seesContracts() && $project->contract)<div><dt>Müqavilə</dt><dd>№ {{ $project->contract->number }}, {{ $project->contract->dated_on->format('d.m.Y') }}</dd></div>@endif
<div><dt>Cavab lazımdır</dt><dd>{{ $approval->decide_by->format('d.m.Y') }} tarixinə qədər</dd></div>
@if ($approval->effect)<div><dt>Cavab gecikərsə</dt><dd>{{ $approval->effect }}</dd></div>@endif
@if ($approval->note)<div><dt>Qeyd</dt><dd class="lines">{{ $approval->note }}</dd></div>@endif</dl>
<section><h2>Harada və nə qədər</h2>@include('approvals.positions')@include('approvals.already')</section>
@foreach ($approval->options as $option)<section><h2>{{ $approval->options->count() > 1 ? "Variant {$loop->iteration}: " : '' }}{{ $option->name }}</h2>
<dl class="facts">@foreach ($option->facts() as $name => $value)<div><dt>{{ $name }}</dt><dd class="lines">{{ $value }}</dd></div>@endforeach
@if ($prices && $option->price !== null)<div><dt>Qiymət</dt><dd>1 {{ $approval->unit() }} üçün {{ price($option->price) }} AZN</dd></div>@endif
@if ($option->papers()->isNotEmpty())<div><dt>Sənədlər</dt><dd>{{ $option->papers()->map(fn ($file, $at) => $file->plainTitle($at + 1))->implode('; ') }}</dd></div>@endif</dl>
@if ($option->photos()->isNotEmpty())<ul class="album">@foreach ($option->photos() as $photo)<li><img src="{{ route('files.show', $photo->id) }}" alt="{{ $option->label() }}, foto {{ $loop->iteration }}"></li>@endforeach</ul>@endif</section>@endforeach
<section><h2>Sifarişçinin qərarı</h2>
@if ($approval->answer)<p><strong>{{ $approval::STATUSES[$approval->answer] }}{{ $approval->answer === 'approved' ? ": {$approval->name()}" : '' }}</strong><br>{{ $approval->decidedText() }}</p>@if ($approval->comment)<p class="lines">{{ $approval->comment }}</p>@endif
@elseif ($approval->status !== 'cancelled' && ! $project->isClosed())<p>☐ Təsdiq edirəm{{ $approval->options->count() > 1 ? ', variant № ________' : '' }}</p><p>☐ Dəyişiklik istəyirəm</p><p>☐ Rədd edirəm</p>
<dl class="facts sign"><div><dt>Şərh</dt><dd></dd></div><div><dt>Ad, soyad, vəzifə</dt><dd></dd></div><div><dt>İmza</dt><dd></dd></div><div><dt>Tarix</dt><dd></dd></div></dl>@endif</section>
</main>
</body>
</html>
