{{-- $where: the list has works of several projects --}}
@foreach ($list as $work)@php($late = $work->daysLate())<a class="row" href="{{ route('preparations.show', $work->id) }}"><strong>{{ $work->title }}</strong><span class="hint">Məsul: {{ $work->responsible->full_name }}<br>
@if ($work->status === 'skipped')Səbəb: {{ $work->skip_reason }}@else Plan: {{ $work->planned_on->format('d.m.Y') }}@if ($work->done_on), hazır olub: {{ $work->done_on->format('d.m.Y') }}@endif @if ($late)<span class="loss">({{ $late }} gün {{ $work->isOpen() ? 'gecikir' : 'gec' }})</span>@endif @endif
@if ($where ?? false)<br>{{ $work->project->title() }}@endif</span>@include('partials.status', ['status' => $work->state(), 'names' => $work::STATUSES])</a>
@endforeach
