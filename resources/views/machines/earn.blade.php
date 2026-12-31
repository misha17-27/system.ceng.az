{{-- What the reports do not count by themselves: a time that somebody has forgotten to write there, and a whole sum. The orange button stands here only if none stands at the price. --}}
@if ($edits && App\Support\Labour\Accruing::obstacle($deal, null) === null)
<p class="hint">{{ $deal->kind === 'fixed' ? 'İş bitəndə “Hesabla” düyməsini basın: bütün məbləğ bir dəfəyə hesablanır. Hesabatdakı saatlar yalnız məlumat üçündür.' : 'Hesabat təsdiqlənəndə haqqı özü hesablanır. Hesabatda yazmaq yaddan çıxıbsa, vaxtı burada yazın.' }}</p>
<div class="actions" style="margin-bottom:18px"><a class="btn quiet" href="{{ route('accruals.create', $deal->id) }}">{{ $deal->kind === 'fixed' ? 'Hesabla' : 'Yaddan çıxan vaxtı yaz' }}</a></div>
@endif
