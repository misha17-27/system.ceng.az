@extends('layout')
@section('title', 'Smetanın yoxlanması')
@section('content')
@php(['rows' => $rows, 'errors' => $problems, 'info' => $info, 'new_sites' => $newSites] = $draft->data)
@php($unpriced = count(array_filter($rows, fn ($row) => $row['sale_price'] === null)))
<p class="crumb"><a href="{{ $draft->project->url() }}">{{ $draft->project->title() }}</a></p><h1>Smetanın yoxlanması</h1><p class="hint">{{ $draft->filename }}, {{ count($rows) }} mövqe</p>
@if ($problems)
<p class="note error" role="alert"><strong>{{ count($problems) }} səhv tapıldı.</strong> Smeta saxlanılmadı. Səhvləri Excel faylında düzəldin və faylı yenidən yükləyin.</p>
<table class="grid"><thead><tr><th>Sətir</th><th>Ad</th><th>Səhv</th></tr></thead><tbody>
@foreach (array_slice($problems, 0, 200) as $problem)<tr><td class="code">{{ $problem['row'] }}</td><td class="what"><strong>{{ $problem['name'] ?: 'Adsız' }}</strong></td><td class="wrong">{{ $problem['text'] }}</td></tr>@endforeach</tbody></table>
@if (count($problems) > 200)<p class="hint">İlk 200 səhv göstərilir.</p>@endif
<p><a class="btn" href="{{ route('estimates.create', $draft->project_id) }}">Düzəldilmiş faylı yüklə</a></p>
@else
<p class="note success">Səhv tapılmadı. Məlumatları yoxlayın və saxlayın.</p>
@if ($unpriced)<p class="note warning">{{ $unpriced }} mövqenin satış qiyməti yoxdur. Onları sonra qiymət təklifində yazacaqsınız.</p>@endif
@if ($newSites)<p>Yeni binalar yaradılacaq: @foreach ($newSites as $code => $name)<span class="code">{{ $code }}</span> {{ $name }}{{ $loop->last ? '' : ', ' }}@endforeach</p>@endif
<form method="post" class="narrow left">@csrf @include('partials.once')
@include('partials.input', ['name' => 'number', 'label' => 'Smetanın nömrəsi', 'value' => $info['number']])
@include('partials.input', ['name' => 'dated_on', 'label' => 'Tarix', 'type' => 'date', 'value' => $info['dated_on'], 'optional' => true])
@include('partials.input', ['name' => 'vat', 'label' => 'Qiymətlər', 'value' => $info['vat'], 'options' => ['' => 'Seçin'] + App\Models\Estimate::VAT])
<div class="actions"><button class="btn">Smetanı saxla</button><a class="btn quiet" href="{{ route('estimates.create', $draft->project_id) }}">Başqa fayl</a></div></form>
<h2>İlk mövqelər</h2>
<table class="grid"><thead><tr><th>Kod</th><th>Ad</th><th class="n">Miqdar</th><th class="n">Satış</th></tr></thead><tbody>
@foreach (array_slice($rows, 0, 20) as $row)<tr><td class="code">{{ $row['site'] }}-{{ $row['seq'] }}</td><td class="what"><strong>{{ $row['name'] }}</strong><span class="hint">{{ $row['section'] }}</span></td><td class="n" data-l="Miqdar">{{ qty($row['quantity']) }} {{ $row['unit'] }}</td><td class="n" data-l="Satış">@if ($row['sale_price'] === null)<span class="unknown">yazılmayıb</span>@else{{ azn($row['sale_price']) }}@endif</td></tr>@endforeach</tbody></table>
@endif
@endsection
