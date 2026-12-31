{{-- What nobody has been paid for yet, and the two buttons that decide about it. The orange one stands here only if none stands at the price. --}}
@php([$left, $over] = $deal->isCompared() ? [$wages->jobs[$deal->job_id]->left, $wages->jobs[$deal->job_id]->over] : [null, null])
@php($main = $sees && $user->editsPrices() && $deal->rates->isEmpty() ? 'btn quiet' : 'btn')
@php($hand = $edits && App\Support\Labour\Accruing::obstacle($deal, $room) === null)
@if ($over?->isPositive())<p class="note warning"><strong>{{ $amount($over) }} artıq hesablanıb.</strong> @if ($edits)Artıq hesablamanı aşağıda açıb ləğv edin və ya “Düzəliş et” düyməsi ilə “Əvvəl hesablaşılıb” həcmini azaldın. Ondan sonra bu iş üzrə yeni hesablama yazmaq olar.@elseif ($open)Bunu layihə rəhbəri düzəldir.@endif</p>
@elseif ($left?->isPositive())<p class="{{ $open ? 'note warning' : 'hint' }}"><strong>İş haqqı hesablanmayıb: {{ $amount($left) }}.</strong> @if ($edits){{ $performer->name }} görübsə, “Hesabla” düyməsini basın. Maaş alan öz işçilərimiz görübsə, “Öz işçilərimiz görüb” düyməsini basın.@elseif ($open)Haqqı layihə rəhbəri hesablayır.@endif</p>
@if ($hand)<div class="actions" style="margin-bottom:18px"><a class="{{ $main }}" href="{{ route('accruals.create', $deal->id) }}">Hesabla</a><a class="btn quiet" href="{{ route('deals.settle', $deal->id) }}">Öz işçilərimiz görüb</a></div>@endif
@elseif ($hand)<p class="hint">{{ match (true) {
    $deal->isCompared() => "Hesabatlara görə qalan işi öz işçilərimiz görüb. {$performer->name} görübsə, “Hesabla” düyməsini basın.",
    $deal->kind === 'volume' => 'Görülən həcmi “Hesabla” düyməsi ilə yazın.',
    default => 'İş bitəndə “Hesabla” düyməsini basın: bütün məbləğ bir dəfəyə hesablanır.',
} }}</p><div class="actions" style="margin-bottom:18px"><a class="btn quiet" href="{{ route('accruals.create', $deal->id) }}">Hesabla</a></div>@endif
