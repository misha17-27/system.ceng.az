{{-- Under the totals: they are those of the estimate, which does not have what the company gives for the same price. --}}
@php([$sum, $unknown] = $check->included())
@if ($sum->isPositive() || $unknown)<p class="note warning">@if ($sum->isPositive())Mövcud qiymətə daxil edilən, smetada olmayan xərc: {{ azn($sum) }} AZN. Maya dəyərinə daxil deyil. Onunla birlikdə plan mənfəəti: {{ azn($total->profit->minus($sum)) }} AZN. @endif
@if ($unknown)Mövcud qiymətə daxil edilən {{ $unknown }} fərqin xərci məlum deyil və maya dəyərinə daxil edilməyib. @endif
@can('check-drawings')<a href="{{ route('check', $project->id) }}#qerar">Yoxlamanı aç</a>@endcan</p>@endif
