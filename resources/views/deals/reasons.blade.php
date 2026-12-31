{{-- Why a sum is not all of it, one line for a reason. Every name leads to where it is put right. --}}
@foreach ($reasons->groupBy('kind') as $kind => $some)<li>{{ App\Support\Labour\Undone::KINDS[$kind] }}: @foreach ($some->take(5) as $one)<a href="{{ $one->url(auth()->user()) }}">{{ $one->name }}</a>{{ $loop->last ? '' : '; ' }}@endforeach @if ($some->count() > 5) və <a href="{{ route('deals', $project->id) }}">daha {{ $some->count() - 5 }}</a>@endif</li>
@endforeach
