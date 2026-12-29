@extends('layout')
@section('title', 'Smetanın yoxlanması')
@section('content')
@php(['rows' => $rows, 'errors' => $problems, 'info' => $info, 'new_sites' => $newSites] = $data)
<p class="crumb"><a href="{{ $draft->project->url() }}">{{ $draft->project->title() }}</a></p><h1>Smetanın yoxlanması</h1><p class="hint">{{ $draft->filename }}, {{ count($rows) }} mövqe</p>
@if ($problems)
@include('estimates.errors', ['again' => route('estimates.create', $draft->project_id)])
@else
<p class="note success">Səhv tapılmadı. Məlumatları yoxlayın və saxlayın.</p>
@foreach ($repeated as ['estimate' => $estimate, 'count' => $count])<p class="note warning">{{ $count }} mövqe {{ $estimate->number }} smetasında artıq var. Bu fayl onun düzəlişidirsə, onu <a href="{{ route('estimates.renew', $estimate->id) }}">“Yeni versiya” ilə yükləyin</a>: yoxsa həmin mövqelər iki dəfə hesablanacaq.</p>@endforeach

@include('partials.totals')
@if ($newSites)<p>Yeni binalar yaradılacaq: @foreach ($newSites as $code => $name)<span class="code">{{ $code }}</span> {{ $name }}{{ $loop->last ? '' : ', ' }}@endforeach</p>@endif
<form method="post" class="narrow left">@csrf @include('partials.once')
@include('partials.input', ['name' => 'number', 'label' => 'Smetanın nömrəsi', 'value' => $info['number']])
@include('partials.input', ['name' => 'dated_on', 'label' => 'Tarix', 'type' => 'date', 'value' => $info['dated_on'], 'optional' => true])
@include('partials.input', ['name' => 'vat', 'label' => 'Qiymətlər', 'value' => $info['vat'], 'options' => ['' => 'Seçin'] + App\Models\Estimate::VAT])
<div class="actions"><button class="btn">Smetanı saxla</button><a class="btn quiet" href="{{ route('estimates.create', $draft->project_id) }}">Başqa fayl</a></div></form>
<h2>İlk mövqelər</h2>
<table class="grid"><thead><tr><th>Kod</th><th>Ad</th><th class="n">Miqdar</th><th class="n">Satış</th></tr></thead><tbody>
@foreach (array_slice($rows, 0, 20) as $row)<tr><td class="code">{{ $row['site'] }}-{{ $row['seq'] }}</td><td class="what"><strong>{{ $row['name'] }}</strong><span class="hint">{{ $row['section'] }}</span></td><td class="n" data-l="Miqdar">{{ qty($row['quantity']) }} {{ $row['unit'] }}</td><td class="n" data-l="Satış">@if ($row['sale_price'] === null)<span class="unknown">yazılmayıb</span>@else{{ price($row['sale_price']) }}@endif</td></tr>@endforeach</tbody></table>
@endif
@endsection
