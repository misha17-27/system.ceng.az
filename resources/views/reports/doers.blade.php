{{-- "Bu işi kim görüb?" under the volume of a work: a question for every job of this line that is paid by volume on this day. "said" has what the report says already, by the terms. --}}
@if ($questions->count() > 1)<p class="hint">Bu sətirdə bir neçə ayrı iş var. Hər birini kimin gördüyünü ayrıca yazın.</p>@endif
@foreach ($questions as $question)@php($deal = $question->deals->first())
<fieldset class="field"><legend>Bu işi kim görüb?@if ($question->title) <span class="hint">{{ $question->title }}</span>@endif</legend>
@if (! $question->isCompared)
@include('partials.input', ['name' => "rows.{$deal->id}", 'label' => "{$question->names[$deal->id]}, {$deal->unit}", 'optional' => true, 'value' => box($said[$deal->id] ?? null), 'hint' => App\Support\Report\Doers::agreed($deal, $question->left), 'extra' => ['inputmode' => 'decimal', 'autocomplete' => 'off']])
@elseif ($question->deals->count() === 1)@php($known = array_key_exists($deal->id, $said) ? decimal($said[$deal->id] ?? 0) : null)
<input type="hidden" name="ticked[{{ $deal->id }}]" value="0"><label class="check"><input type="checkbox" name="ticked[{{ $deal->id }}]" value="1" @checked((string) old("ticked.{$deal->id}", $known === null || $known->isPositive() ? '1' : '0') === '1')> <span>{{ $question->names[$deal->id] }}</span></label>
@include('partials.input', ['name' => "rows.{$deal->id}", 'label' => 'Hamısı deyilsə, nə qədərini?', 'optional' => true, 'value' => $known?->isPositive() && ! $known->isEqualTo($quantity) ? box($known) : '', 'hint' => "Yalnız onun gördüyü həcmi yazın, {$deal->unit}.", 'extra' => ['inputmode' => 'decimal', 'autocomplete' => 'off']])
@else<p class="hint">Hər ustanın həcmini yazın, görməyibsə 0.</p>
@foreach ($question->deals as $deal)@include('partials.cell', ['key' => "rows.{$deal->id}", 'label' => "{$question->names[$deal->id]}, {$deal->unit}", 'value' => box($said[$deal->id] ?? null)])@endforeach
@endif
@php($lost = array_filter($question->names, fn ($id) => array_key_exists($id, $said) && $said[$id] === null, ARRAY_FILTER_USE_KEY))
@if ($lost)<p class="note">Köhnə hesabat üzrə haqqı ləğv edilib: {{ implode(', ', $lost) }}. Bu işi o görübsə, yenidən yazın.</p>@endif</fieldset>
@endforeach
