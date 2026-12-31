{{-- Above every part of the cabinet: where one is, and to the staff, who sees it. --}}
<p class="crumb"><a href="{{ route('cabinet.show', $project->id) }}">{{ $project->name }}</a></p>
@if (! auth()->user()->isOutsider())<p class="note {{ $project->opens(request()->route('section')) ? '' : 'warning' }}">{{ $project->opens(request()->route('section')) ? 'Sifarişçi bu səhifəni belə görür.' : 'Sifarişçi bu bölməni görmür. Açsanız, belə görəcək.' }}</p>@endif
<h1>{{ $title }}</h1>
