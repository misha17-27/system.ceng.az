@extends('layout')
@section('title', 'Sifarişçilər')
@section('content')
@include('partials.tabs')
<div class="head"><h1>Sifarişçilər</h1><a class="btn" href="{{ route('customers.create') }}">Yeni sifarişçi</a></div>
@forelse ($customers as $customer)<a class="row" href="{{ route('customers.edit', $customer) }}"><strong>{{ $customer->name }}</strong><span class="hint">{{ collect([$customer::SECTORS[$customer->sector], $customer->phone])->filter()->implode(', ') }}</span><b>{{ $customer->projects_count }} layihə{{ $customer->tenders_count ? ", {$customer->tenders_count} tender" : '' }}</b></a>
@empty<p class="empty">Hələ sifarişçi yoxdur. Layihə yaratmaq üçün əvvəlcə sifarişçi əlavə edin.</p>@endforelse
@endsection
