{{-- What the customer was sent, who has opened it, what was answered and when: all of it, the newest first. The sums, the words of the answer and the paper are only for those who see sale prices.
     $people: who of the customer may answer, for those who can do something about it as long as an answer is wanted, otherwise null. --}}
@php([$sale, $drops, $last] = [auth()->user()->seesSale(), auth()->user()->editsProjects() && ! $project->isClosed(), $change->lastSheet()])
@if ($change->answers->isNotEmpty() || $people?->isEmpty())<section id="cavablar"><h2>Sifarişçinin cavabı</h2>
@include('partials.said', ['at' => 'cavablar'])
@includeWhen($people && ($people->isEmpty() || $change->status === 'asked'), 'changes.who')
@foreach ($change->answers->reverse() as $sheet)@php($waits = $change->status === 'asked' && $sheet->is($last))<div class="row"><strong>{{ $sheet->sent_at ? "{$sheet->sent_at->format('d.m.Y H:i')}, göndərilib" : "{$sheet->answered_at->format('d.m.Y H:i')}, kağızdan yazılıb" }}@if ($sale)<br>{{ App\Support\Change\CustomerView::inWords($sheet->amount, $sheet->days) }}@endif</strong>
<div class="hint">@if ($sheet->sent_at)Göndərib: {{ $sheet->sender->full_name }}. Cavab {{ $sheet->answer_by->format('d.m.Y') }} tarixinə qədər.
@if ($sheet->seen_at)<br>Açıb: {{ $sheet->viewer->full_name }}, {{ $sheet->seen_at->format('d.m.Y H:i') }}.@elseif ($waits)<br>Sifarişçi vərəqi hələ açmayıb.@endif @endif
@if ($sheet->answer)@if ($sheet->sent_at)<br>@endif{{ $sheet->answer === 'yes' ? 'Razıdır' : 'Razı deyil' }}: {{ $sheet->answeredText() }}.@if ($sheet->isOnPaper()) Sistemə yazıb: {{ $sheet->user->full_name }}.@endif @endif
@if ($sale)@if ($sheet->comment)<p class="lines">“{{ $sheet->comment }}”</p>@endif
@include('partials.files', ['files' => $sheet->attachments])
@foreach ($drops ? $sheet->attachments : [] as $file)@include('partials.danger', ['bag' => "sil{$file->id}", 'action' => route('changes.paper.drop', [$change->id, $file->id]), 'text' => 'Sil: '.Str::limit($file->original_name, 40), 'question' => 'Fayl sistemdən silinəcək, sifarişçi də onu görməyəcək. Başqa sənədi yoxdursa, bu cavab da sayılmayacaq.', 'yes' => 'Bəli, sil'])@endforeach
<p style="margin:6px 0 0"><a href="{{ route('changes.print', [$change->id, 'vereq' => $sheet->id]) }}">Vərəqə bax</a></p>@endif</div>
<span class="tag {{ match (true) { $sheet->answer === 'yes' => 'active', $sheet->answer === 'no', $waits && $sheet->answer_by->isBefore(today()) => 'loss', $waits => 'preparing', default => '' } }}">{{ match (true) { $sheet->answer === 'yes' => 'Razıdır', $sheet->answer === 'no' => 'Razı deyil', $waits => 'Cavab gözlənilir', default => 'Cavabsız qalıb' } }}</span></div>@endforeach</section>@endif
