{{-- The customer has answered on paper: who has signed it, when, and the paper itself. --}}
@php($bag = $errors->getBag('kagiz'))
@php($had = fn (string $name, mixed $else = '') => $bag->any() ? old($name, $else) : $else)
<details class="more wideopen" id="kagiz" style="margin-top:0" @if ($bag->any()) open @endif><summary class="btn quiet">Cavabı kağız üzərində almışam</summary>
<form class="narrow left" method="post" action="{{ route('approvals.paper', $approval->id) }}" enctype="multipart/form-data">@csrf
<fieldset class="field @if ($bag->has('answer')) bad @endif"><legend>Sifarişçi nə deyib?</legend>@foreach (['approved' => 'Təsdiq edir', 'changes' => 'Dəyişiklik istəyir', 'refused' => 'Rədd edir'] as $answer => $name)<label class="check"><input type="radio" name="answer" value="{{ $answer }}" required @checked($had('answer') === $answer)> {{ $name }}</label>@endforeach
@if ($bag->has('answer'))<p class="wrong" role="alert">{{ $bag->first('answer') }}</p>@endif</fieldset>
@if ($approval->options->count() > 1)<fieldset class="field @if ($bag->has('option')) bad @endif"><legend>Hansı məhsulu seçib?</legend>@foreach ($approval->options as $option)<label class="check"><input type="radio" name="option" value="{{ $option->id }}" @checked((string) $had('option') === (string) $option->id)> {{ $option->label() }}</label>@endforeach
@if ($bag->has('option'))<p class="wrong" role="alert">{{ $bag->first('option') }}</p>@endif</fieldset>@endif
@foreach (['decided_name' => ['Kim imzalayıb?', 'text', 'Adı, soyadı və vəzifəsi'], 'decided_on' => ['Nə vaxt imzalayıb?', 'date', null]] as $name => [$label, $type, $hint])<div class="field @if ($bag->has($name)) bad @endif"><label for="{{ $name }}">{{ $label }}</label><input id="{{ $name }}" name="{{ $name }}" type="{{ $type }}" value="{{ $had($name) }}" required @if ($type === 'date') max="{{ today()->format('Y-m-d') }}" @else maxlength="150" @endif>@if ($hint)<div class="hint">{{ $hint }}</div>@endif
@if ($bag->has($name))<p class="wrong" role="alert">{{ $bag->first($name) }}</p>@endif</div>@endforeach
<div class="field @if ($bag->has('comment')) bad @endif"><label for="comment">Sifarişçinin şərhi <span class="hint">təsdiq edibsə, istəyə bağlı</span></label><textarea id="comment" name="comment" rows="3" maxlength="1000">{{ $had('comment') }}</textarea>@if ($bag->has('comment'))<p class="wrong" role="alert">{{ $bag->first('comment') }}</p>@endif</div>
@php($wrong = collect($bag->get('files*'))->flatten()->unique())<div class="field @if ($wrong->isNotEmpty()) bad @endif"><label for="signed">İmzalanmış sənəd</label><input id="signed" type="file" name="files[]" multiple required accept=".jpg,.jpeg,.png,.pdf"><div class="hint">Skan və ya foto, ən çox {{ $papers }} fayl.@if ($bag->any()) Fayl seçmişdinizsə, onu yenidən seçin.@endif</div>
@foreach ($wrong as $message)<p class="wrong" role="alert">{{ $message }}</p>@endforeach</div>
<button class="btn">Qərarı yaz</button></form></details>
