@php($tabs = App\Support\Menu::tabs(auth()->user()))
@if ($tabs->isNotEmpty())<nav class="tabs" aria-label="Bölmənin səhifələri">@foreach ($tabs as $tab)<a href="{{ $tab->url }}" @if ($tab->here) aria-current="page" @endif>{{ $tab->name }}</a>@endforeach</nav>@endif
