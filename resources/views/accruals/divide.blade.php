@extends('layout')
@section('title', 'Smeta sətirlərinə böl')
@section('content')
<div class="narrow"><p class="crumb"><a href="{{ route('accruals.show', $accrual->id) }}">{{ $accrual->title() }}</a></p>
<h1>Smeta sətirlərinə böl</h1><p>{{ $deal->performer->name }}, {{ $accrual->about() }}: <strong>{{ azn($accrual->amount) }} AZN</strong>. Hansı işlərə və binalara aiddir? Hamısını bölmək lazım deyil: qalanı “{{ App\Models\AccrualShare::REST }}” kimi qalacaq.</p>
@if ($isFormer)<p class="note">Keçən dəfəki bölgü yazılıb. Yoxlayın və yadda saxlayın.</p>@endif
<form method="post" action="{{ route('accruals.divide', $accrual->id) }}">@csrf @include('partials.mark')
@if ($rows->isNotEmpty())<button class="first" tabindex="-1" aria-hidden="true">Yadda saxla</button>@endif
@error('rows')<p class="wrong" role="alert">{{ $message }}</p>@enderror
@foreach ($rows as $box => $row)@include('partials.cell', ['key' => "rows.{$box}", 'label' => "{$row->name}, AZN", 'value' => $row->amount, 'most' => 20])@endforeach
@if ($rows->isEmpty())<p class="empty">Əvvəlcə işi və ya binanı seçin, sonra məbləğini yazın.</p>@else<p class="hint">Sətri çıxarmaq üçün xanasını boş saxlayın.</p>@endif
<div class="actions" style="margin-bottom:18px"><button class="btn {{ $rows->isEmpty() ? '' : 'quiet' }}" name="add" value="is">İş əlavə et</button>@if ($hasSites)<button class="btn quiet" name="add" value="bina">Bina əlavə et</button>@endif</div>
@if ($rows->isNotEmpty())<button class="btn wide">Yadda saxla</button>@endif</form></div>
@endsection
