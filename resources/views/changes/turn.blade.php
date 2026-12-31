{{-- Whose turn it is, or how it has ended. --}}
@if ($change->isCounting() && $change->counted_at === null && $change->return_reason)<p class="note warning">Yenidən hesablanır.{{-- It may name a price. --}} @if (auth()->user()->seesSale())Səbəb: {{ $change->return_reason }}@endif</p>@endif
<p class="note">{{ $turn->text() }}</p>
@includeWhen($change->isOpen() && ! $project->isClosed() && auth()->user()->countsChanges(), 'changes.problems')
@if ($change->isOpen() && ! $project->isClosed() && $turn->button() === 'mend')<div class="actions"><a class="btn" href="{{ $turn->toMend() }}">Düzəlt</a></div>@endif
