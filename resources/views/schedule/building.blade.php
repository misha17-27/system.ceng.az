{{-- The calendar and the materials of one building. Where the plan is about a single one there is nothing to choose. A month goes along only if somebody has gone to it: otherwise the calendar opens where this building has something. --}}
@if ($sites->count() > 1)<form class="filter one" method="get"><input type="hidden" name="gorunus" value="{{ $view }}">@if (isset($month) && request('ay'))<input type="hidden" name="ay" value="{{ $month->format('Y-m') }}">@endif

<select name="bina" aria-label="Bina"><option value="">Bütün binalar</option>@foreach ($sites as $one)<option value="{{ $one->code }}" @selected($one->id === $site?->id)>{{ $one->code }} {{ $one->name }}</option>@endforeach</select><button class="btn quiet">Göstər</button></form>@endif

