{{-- Who has done a work of the report, see Doers::in(). "waits": the jobs of which some volume belongs to nobody yet. --}}
<span>@if ($about->title){{ $about->title }}. @endif
@if ($about->done || $about->own)Görüb: @foreach ($about->done as $deal => $amount)<a href="{{ route('deals.show', $deal) }}">{{ $about->names[$deal] }}</a> {{ $amount }}@if (! $loop->last || $about->own), @endif @endforeach @if ($about->own)öz işçilərimiz {{ $about->own }}@endif @endif</span>
@if ($about->unsaid !== null)@php($waiting = isset($waits[$about->deal->job_id]))<span class="{{ $waiting || $report->status !== 'approved' ? 'tag preparing' : 'hint' }}">{{ $about->unsaid === '' ? 'Kimin' : "{$about->unsaid} kimin" }} gördüyü yazılmayıb</span>
@if ($edits)<span class="hint">“Dəyiş” düyməsini basın və yazın.</span>@elseif ($waiting)<a href="{{ route('deals.show', $about->deal->id) }}">Haqqı hesabla</a>@endif @endif
