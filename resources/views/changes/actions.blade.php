{{-- What this person can do now. The orange one is $turn->button(), the others stand beside it. As long as something stands in the way, it is above, see changes.turn. --}}
@php($button = $turn->button())
@if ($button === 'forward')<form class="narrow left" style="margin-top:28px" method="post" action="{{ route('changes.forward', $change->id) }}">@csrf<input type="hidden" name="version" value="{{ $check->mark() }}">
@include('partials.input', ['name' => 'note', 'label' => 'Rəy', 'optional' => true, 'textRows' => 3, 'value' => $change->note, 'extra' => ['maxlength' => 1000], 'hint' => 'Şirkət rəhbəri üçün. Sifarişçi və iş icraçısı bunu görmür.'])
<button class="btn">Rəhbərə göndər</button></form>
{{-- A colleague was quicker, and the form has gone with what was typed into it. --}}
@elseif (filled(old('note')))<p class="note">Rəyiniz saxlanılmadı: “{{ old('note') }}”. Lazımdırsa, bunu şirkət rəhbərinə özünüz deyin.</p>@endif
<div class="actions" style="margin-top:28px">
{{-- The orange one stands first, whatever it is. --}}
@if ($button === 'days')<a class="btn" href="{{ route('changes.days', $change->id) }}">Müddət və işlər</a>
@elseif ($button === 'line')<a class="btn" href="{{ route('changes.line', $change->id) }}">Mövqe əlavə et</a>
@elseif ($button === 'ready')<form method="post" action="{{ route('changes.ready', $change->id) }}">@csrf<button class="btn">Hesab hazırdır</button></form>
@elseif ($button === 'approve')<form method="post" action="{{ route('changes.approve', $change->id) }}">@csrf<input type="hidden" name="version" value="{{ $check->mark() }}"><button class="btn">Təsdiqlə</button></form>
@elseif ($button === 'send')<a class="btn" href="{{ route('changes.send', $change->id) }}">Sifarişçiyə göndər</a>@endif
{{-- What an old page asks about is refused: the customer may have answered since. --}}
@php($stands = App\Support\Change\Changes::stands($change))
@php($again = ['mark' => $stands, 'bag' => 'geri', 'action' => route('changes.back', $change->id), 'text' => 'Yenidən hesabla', 'isMain' => $button === 'back', 'question' => 'Sorğu yenidən hesablanacaq. Nəyi düzəltmək lazımdır?', 'yes' => 'Bəli, qaytar'])
@includeWhen($button === 'back', 'partials.danger', $again)
{{-- Once there are lines or works, the white ones stand below them, and that for the sum below the sum. --}}
@if ($button !== 'line' && $turn->may('line') && $rows->isEmpty())<a class="btn quiet" href="{{ route('changes.line', $change->id) }}">Mövqe əlavə et</a>@endif
@if ($button !== 'days' && $turn->may('days') && $works->isEmpty())<a class="btn quiet" href="{{ route('changes.days', $change->id) }}">Müddət və işlər</a>@endif
@includeWhen($turn->may('amount') && $sums->isEmpty(), 'changes.amount', ['opens' => 'Yalnız məbləğ dəyişir'])
@if ($button !== 'ready' && $turn->may('ready') && ! $turn->missing('ready'))<form method="post" action="{{ route('changes.ready', $change->id) }}">@csrf<button class="btn quiet">Hesab hazırdır</button></form>@endif
{{-- Whoever has pressed the wrong button in the cabinet gets the same sheet once more. --}}
@if ($button !== 'send' && $turn->may('send') && $sums->isRefused())<a class="btn quiet" href="{{ route('changes.send', $change->id) }}">{{ $change->lastSheet() ? 'Sifarişçiyə yenidən göndər' : 'Sifarişçiyə göndər' }}</a>@endif
@if ($turn->may('print'))<a class="btn quiet" href="{{ route('changes.print', $change->id) }}">Çap üçün</a>@endif
@if ($turn->may('paper') && ! $project->isClosed())@include('changes.paper')
{{-- The request has moved on while this was typed, and the form has gone. --}}
@elseif (old('dated_on') !== null)<p class="note" style="flex-basis:100%">Yazdığınız cavab saxlanılmadı: {{ collect([['yes' => 'razıdır', 'no' => 'razı deyil'][old('answer')] ?? null, old('name'), ($day = strtotime((string) old('dated_on'))) ? date('d.m.Y', $day) : null, filled(old('comment')) ? '“'.old('comment').'”' : null])->filter()->implode(', ') }}. Lazımdırsa, hesab bitəndən sonra onu sənədi ilə birlikdə yenidən yazın.</p>@endif
@includeWhen($button !== 'back' && $turn->may('back'), 'partials.danger', $again)
@if ($turn->may('refuse'))@include('partials.danger', ['mark' => $stands, 'bag' => 'redd', 'action' => route('changes.refuse', $change->id), 'text' => 'Rədd et', 'question' => 'Müqavilədə heç nə dəyişməyəcək, sorğu tarixçədə qalacaq. Səbəbi iş icraçısı da oxuyacaq: qiymət yazmayın.', 'yes' => 'Bəli, rədd et'])@endif
{{-- Two buttons that end it would only puzzle whoever may refuse it. --}}
@if ($turn->may('withdraw') && ! $turn->may('refuse'))@include('partials.danger', ['mark' => $stands, 'bag' => 'gerigotur', 'action' => route('changes.withdraw', $change->id), 'text' => 'Geri götür', 'question' => 'Sorğu tarixçədə qalacaq, amma müqavilədə heç nə dəyişməyəcək. Niyə lazım deyil?'.($change->user_id === auth()->id() ? '' : ' Səbəbi iş icraçısı da oxuyacaq: qiymət yazmayın.'), 'yes' => 'Bəli, geri götür'])@endif
</div>
