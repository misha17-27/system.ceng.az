@foreach ($menu as $name => $pages)<a href="{{ $pages[0]->url }}" @if ($pages->contains('here', true)) aria-current="page" @endif>{{ $name }}</a>@endforeach
