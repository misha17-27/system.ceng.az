{{-- What has just been done, or a warning. When the browser goes straight to one part of a page, it stands in that part: see Controller::toPart(). --}}
@if (session('place') === $at)@foreach (['success', 'warning'] as $kind)@if (session($kind))<p class="note {{ $kind }}" role="status">{{ session($kind) }}</p>@endif
@endforeach @endif
