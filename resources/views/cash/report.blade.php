@extends('layout')
@section('title', 'Kassa hesabatı')
@section('content')
<p class="crumb"><a href="{{ route('cash') }}">Kassa və bank</a></p><h1>Dövr üzrə hesabat</h1>
<form class="filter dates" method="get">
@include('partials.input', ['name' => 'bas', 'label' => 'Hansı tarixdən', 'type' => 'date', 'value' => $period['bas']])
@include('partials.input', ['name' => 'son', 'label' => 'Hansı tarixə qədər', 'type' => 'date', 'value' => $period['son']])
<button class="btn">Göstər</button></form>
@if ($rows?->isEmpty())<p class="empty">Bu dövrdə hələ hesab yox idi.</p>@elseif ($rows)
<table class="grid wide"><thead><tr><th>Hesab</th>@foreach (App\Support\Money\Cash::COLUMNS as $name)<th class="n">{{ $name }}</th>@endforeach</tr></thead><tbody>
@foreach ([...$rows, ['name' => 'Cəmi', ...App\Support\Money\Cash::total($rows)]] as $row)<tr><td class="what"><strong>{{ $row['name'] }}</strong></td>@foreach (App\Support\Money\Cash::COLUMNS as $column => $name)<td class="n" data-l="{{ $name }}">@if ($loop->first || $loop->last)<strong>{{ azn($row[$column]) }}</strong>@else{{ azn($row[$column]) }}@endif</td>@endforeach</tr>@endforeach</tbody></table>
<p class="hint">Məbləğlər AZN ilədir. Geri alınan əməliyyat öz sütunundan çıxılır.</p>
<a class="btn quiet" href="{{ route('cash.excel', $period) }}">Excel faylını yüklə</a>@endif
@endsection
