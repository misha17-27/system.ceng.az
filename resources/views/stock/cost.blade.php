{{-- A building that is not among them has used nothing of the company's. Null: it has, and no price is known. --}}
<td class="n" data-l="İstifadənin dəyəri">@if (array_key_exists($of, $worth) && $worth[$of] === null)<span class="unknown">məlum deyil</span>@else{{ azn($worth[$of] ?? 0) }} AZN @endif</td>
