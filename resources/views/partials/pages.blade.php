{{-- With boxes to type in on the page the buttons belong to their form ("saves"): what has been typed is kept first. --}}
@if ($list->hasPages())<nav class="actions" style="margin-top:14px" aria-label="Səhifələr">@if ($saves ?? false)
@unless ($list->onFirstPage())<button class="btn quiet" name="action" value="back">{{ $back }}</button>@endunless @if ($list->hasMorePages())<button class="btn quiet" name="action" value="next">{{ $next }}</button>@endif
@else
@unless ($list->onFirstPage())<a class="btn quiet" href="{{ $list->previousPageUrl() }}">{{ $back ?? 'Yenilər' }}</a>@endunless @if ($list->hasMorePages())<a class="btn quiet" href="{{ $list->nextPageUrl() }}">{{ $next ?? 'Əvvəlkilər' }}</a>@endif
@endif</nav>@endif
