@extends('layout')
@section('title', $title)
@section('content')
<div class="narrow"><p class="crumb"><a href="{{ $list ?? $url }}">Siyahıya qayıt</a></p><h1>Bu əlavə detaldır?</h1>
<p>Məsələn, bolt və ya bərkidici smetadakı əsas materialın əlavə detalıdır.</p>
<div class="actions"><a class="btn wide" href="{{ $url }}?{{ http_build_query([...$keep, 'elave' => 1, 'esas' => 'sec']) }}">Bəli, əsas materialı seçim</a><a class="btn quiet wide" href="{{ $url }}?{{ http_build_query([...$keep, 'elave' => 1, 'esas' => 'yox']) }}">Xeyr, ayrıca materialdır</a></div></div>
@endsection
