{{-- What can be chosen in this report, and nothing else. What was chosen for another one goes along unseen. --}}
@php([$keys, $here] = [$report::keys(), fn (string $key) => in_array($key, $report::keys(), true)])
@php($hidden = array_diff_key($choice->with(), array_flip(['sehife', ...$here('dovr') && $report->hasDays() ? ['dovr', 'bas', 'son'] : [], ...array_diff($keys, ['kim', 'dovr'])])))
@php($to = fn (array $more) => route(request()->route()->getName(), $choice->with($more)))
<form class="filter choose" method="get">@foreach ($hidden as $key => $value)<input type="hidden" name="{{ $key }}" value="{{ $value }}">@endforeach

@if ($here('ad') && ! $report->hasDays())@include('partials.input', ['name' => 'ad', 'label' => 'Ad', 'value' => $choice->word('ad'), 'optional' => true, 'extra' => ['maxlength' => 100]])@endif
@if ($here('dovr') && $report->hasDays())@include('partials.input', ['name' => 'bas', 'label' => 'Hansı tarixdən', 'type' => 'date', 'value' => $choice->from ?? $choice->word('bas'), 'optional' => true])
@include('partials.input', ['name' => 'son', 'label' => 'Hansı tarixə qədər', 'type' => 'date', 'value' => $choice->until ?? $choice->word('son'), 'optional' => true])@endif
@if ($here('gun'))@include('partials.input', ['name' => 'gun', 'label' => 'Hansı günə', 'type' => 'date', 'value' => $choice->word('gun') ?: today()->format('Y-m-d'), 'extra' => ['max' => today()->format('Y-m-d')]])@endif
@if ($choice->projects->count() > 1)@include('partials.input', ['name' => 'layihe', 'label' => 'Layihə', 'value' => $choice->project?->id, 'options' => ['' => $report instanceof App\Support\Summary\PlanReport ? 'Seçin' : 'Bütün layihələr'] + $choice->projects->map->title()->all()])@endif
@if ($here('bina') && $choice->project && $choice->project->sites->count() > 1)@include('partials.input', ['name' => 'bina', 'label' => 'Bina', 'value' => $choice->site?->code, 'options' => ['' => 'Bütün binalar'] + $choice->project->sites->mapWithKeys(fn ($site) => [$site->code => "{$site->code} {$site->name}"])->all()])@endif
@if ($more = array_intersect(['q', 'mesul', 'usta', 'yazan', 'movqesiz', 'sifarisci'], $keys))<details class="more" @if (array_filter($more, $choice->has(...))) open @endif><summary class="btn quiet">Daha çox filtr</summary><div class="filter choose">
@if ($here('nov'))@include('partials.input', ['name' => 'nov', 'label' => 'Növ', 'value' => $report->kind(), 'options' => ['' => 'Bütün növlər'] + $report->names()])@endif
@if ($here('q'))@include('partials.input', ['name' => 'q', 'label' => 'Kod və ya ad', 'value' => $choice->word('q'), 'optional' => true, 'extra' => ['maxlength' => 100]])@endif
@foreach (['mesul' => 'Məsul şəxs', 'yazan' => 'Kim yazıb?', 'usta' => 'Usta və ya texnikanın sahibi', 'sifarisci' => 'Sifarişçi'] as $key => $name)@if ($here($key) && ($people = $choice->options($key)))@include('partials.input', ['name' => $key, 'label' => $name, 'value' => $choice->word($key), 'options' => ['' => 'Hamısı'] + $people])@endif @endforeach
@if ($here('movqesiz'))<label class="check"><input type="checkbox" name="movqesiz" value="{{ $choice->word('movqesiz') ?: 1 }}" @checked($choice->has('movqesiz'))> <span>Yalnız mövqesiz xərclər</span></label>@endif</div></details>@endif
<div class="actions"><button class="btn quiet">Göstər</button>@if ($choice->with())<a class="btn quiet" href="{{ url()->current() }}">Təmizlə</a>@endif</div></form>
