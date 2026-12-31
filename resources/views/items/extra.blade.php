{{-- What the page has to say about a material outside the estimate, see App\Support\Supply\ExtraRecord. $records: by material. --}}
@php($record = $records[$extra->id])
<p>Səbəb: {{ $extra->reason }}</p><p class="hint">{{ $extra->parent ? "Əsas material: {$extra->parent->code()} {$extra->parent->name}" : 'Ayrıca material' }}. Yazdı: {{ $extra->user->full_name }}</p>
@if ($amounts = $record->amounts($extra->unit))<p>{{ $amounts }}</p>@endif
@if ($record->isPaid())@php($cost = $record->cost())<p>{{ $extra->line_id === null ? 'Büdcədə yoxdur' : 'Müqavilə dəyişikliyi ilə smetaya əlavə olunub' }}, @if ($cost === null)<span class="unknown">qiyməti məlum deyil</span>@else{{ $extra->line_id === null ? 'əlavə xərc' : 'xərc' }}: <strong>{{ azn($cost) }} AZN</strong> @if ($record->isPartial())<span class="partial">natamam: bəzi qiymətlər məlum deyil</span>@endif @endif</p>@endif
@if ($record->people)<p class="hint">{{ $extra->isApproved() ? 'Təsdiqlədi' : 'Məsul' }}: {{ implode(', ', $record->people) }}</p>@endif
