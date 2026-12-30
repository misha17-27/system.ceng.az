{{-- What this person can do now. The orange one is $turn->button(), the others stand beside it. --}}
<div class="actions" style="margin-top:28px">
@if ($turn->may('back'))@include('partials.danger', ['bag' => 'geri', 'action' => route('changes.back', $change->id), 'text' => 'Yenidən hesabla', 'question' => 'Sorğu yenidən hesablanacaq. Nəyi düzəltmək lazımdır?', 'yes' => 'Bəli, qaytar'])@endif
@if ($turn->may('withdraw'))@include('partials.danger', ['bag' => 'gerigotur', 'action' => route('changes.withdraw', $change->id), 'text' => 'Geri götür', 'question' => 'Sorğu tarixçədə qalacaq, amma müqavilədə heç nə dəyişməyəcək. Niyə lazım deyil? Səbəbi iş icraçısı da oxuyacaq: qiymət yazmayın.', 'yes' => 'Bəli, geri götür'])@endif
</div>
