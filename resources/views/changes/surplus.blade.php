{{-- Material that nobody needs once it is in force, and what is to become of it. When it is in force, "Yoxlayın" says what is still too much. --}}
@php([$user, $bag, $answers] = [auth()->user(), $errors->getBag('artiq'), $turn->may('surplus')])
@if ($left->isNotEmpty() || filled($change->surplus))<section id="artiq"><h2>Artıq qalan material</h2>
@include('partials.said', ['at' => 'artiq'])
@if ($left->isNotEmpty())<p>Dəyişiklik təsdiqlənəndən sonra bu material heç bir işə lazım olmayacaq: alınan, yolda olan və işlənən miqdar yeni həcmdən çoxdur.</p>
@foreach ($left as $one)<a class="row" href="{{ route('stock.item', [$project->id, $one->item->ref()]) }}"><strong><span class="code">{{ $one->item->code() }}</span> {{ $one->item->name }}</strong><span class="hint">{{ $one->item->hint() }}@if ($one->own->isZero())<br>Hamısını sifarişçi gətirib
@elseif ($user->seesCosts())<br>{{ $one->own->isLessThan($one->quantity) ? 'Şirkətin payı ən çoxu '.qty($one->own)." {$one->item->unit}. " : '' }}{{ $one->money === null ? 'Alış qiyməti məlum deyil' : 'Alış qiyməti ilə '.azn($one->money).' AZN' }}@endif</span><b>{{ qty($one->quantity) }} {{ $one->item->unit }}</b></a>@endforeach
@include('partials.pages', ['list' => $left, 'back' => 'Əvvəlki səhifə', 'next' => 'Növbəti səhifə'])
@elseif ($change->isOpen())<p class="hint">Hazırda artıq qalan material yoxdur.</p>@endif
@if ($answers)<form class="narrow left" style="margin-top:16px" method="post" action="{{ route('changes.surplus', $change->id) }}">@csrf @include('partials.mark', ['version' => seen($change->surplus), 'within' => 'artiq'])
@if ($bag->has('moved'))<p class="note error" role="alert">{{ $bag->first('moved') }}</p>@endif
<div class="field @if ($bag->has('surplus')) bad @endif"><label for="surplus">Artıq qalan material nə olacaq?</label><textarea id="surplus" name="surplus" rows="3" maxlength="300" required>{{ $bag->any() ? old('surplus') : $change->surplus }}</textarea>
<div class="hint">Məsələn: təchizatçıya qaytarılacaq, başqa binaya veriləcək, anbarda qalacaq. Qiymət yazmayın: bunu iş icraçısı da oxuyur.</div>@if ($bag->has('surplus'))<p class="wrong" role="alert">{{ $bag->first('surplus') }}</p>@endif</div>
<button class="btn quiet">Cavabı saxla</button></form>
@elseif (filled($change->surplus))<p class="lines" style="margin-top:16px"><strong>Nə olacaq:</strong> {{ $change->surplus }}</p>@endif</section>@endif
