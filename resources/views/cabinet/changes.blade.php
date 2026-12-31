{{-- Everything that the customer was asked about the contract: what waits for an answer first, then the newest. $agrees: whether this person may answer. --}}
<section id="deyisiklikler"><h2>Müqavilə dəyişiklikləri</h2>
@foreach ($changes as $change)@php([$view, $sheet] = [new App\Support\Change\CustomerView($change), $change->lastSheet()])
@php([$colour, $state] = $view::STATES[$view->state])<a class="row" href="{{ route('cabinet.change', [$project->id, $sheet->id]) }}"><strong>№ {{ $change->number }}. {{ Str::limit($sheet->what, 140) }}</strong><span class="hint">{{ $view->difference() }}<br>{{ match (true) {
    $view->state === 'asked' => "Cavab {$sheet->answer_by->format('d.m.Y')} tarixinə qədər ".($sheet->answer_by->isBefore(today()) ? 'lazım idi' : 'lazımdır'),
    $view->state === 'approved' => "Qüvvəyə minib: {$change->decided_at->format('d.m.Y')}",
    in_array($view->state, ['yes', 'no'], true) => $change->lastAnswer()->answeredText(),
    default => "Göndərilib: {$sheet->sent_at->format('d.m.Y')}",
} }}</span><span class="tag {{ $view->state === 'asked' && $sheet->answer_by->isBefore(today()) ? 'loss' : $colour }}">{{ $view->state === 'asked' && $agrees ? 'Cavabınız gözlənilir' : $state }}</span></a>@endforeach
@include('partials.pages', ['list' => $changes])</section>
