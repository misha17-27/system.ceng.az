{{-- A part of the page where the reason is seen. "way" is what App\Support\Change\Source::on() says, "text" why the contract has to change. --}}
@if ($way)<section id="deyisiklik"><h2>Müqavilə dəyişikliyi</h2><p>{{ $way->change ? 'Bunun üçün dəyişiklik sorğusu artıq var.' : $text }}</p>
<div class="actions" style="align-items:center">@include('changes.from', ['source' => $way->key, 'change' => $way->change, 'mayAsk' => true])</div></section>@endif
