{{-- How far the customer's agreement to a material has come. Nothing is said about what needs none. --}}
@php($state = $clearance->state($item))
@if ($state !== 'free')@php($question = $state === 'approved' ? $clearance->inForce($item) : $clearance->question($item))<span class="hint">Sifarişçinin təsdiqi: <span class="tag plain {{ $clearance::TONES[$state] }}">{{ $clearance->text($item) }}</span>
@if ($linked ?? true)@if ($question?->isOpenTo(auth()->user()))<a href="{{ route('approvals.show', $question->id) }}">Sorğuya bax</a>@elseif (! $question && ! $project->isClosed() && auth()->user()->editsApprovals())<a href="{{ route('approvals.create', [$project->id, 'movqe' => $item->ref()]) }}">Sorğu hazırla</a>@endif @endif</span>@endif
