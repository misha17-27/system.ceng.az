@extends('layout')
@section('title', $title)
@section('content')
<div class="narrow"><p class="crumb"><a href="{{ $url }}">Siyahıya qayıt</a></p><h1>Bu əlavə detaldır?</h1>
<p>Məsələn, bolt və ya bərkidici smetadakı əsas materialın əlavə detalıdır.</p>
<div class="actions"><a class="btn wide" href="{{ $url }}?elave=1&amp;esas=sec">Bəli, əsas materialı seçim</a><a class="btn quiet wide" href="{{ $url }}?elave=1&amp;esas=yox">Xeyr, ayrıca materialdır</a></div></div>
@endsection
