@php($to = fn ($month, $on = null) => route('schedule', array_filter([$project->id, 'gorunus' => 'teqvim', 'ay' => $month->format('Y-m'), 'bina' => $site?->code, 'gun' => $on?->format('Y-m-d')])))
@php($several = $sites->count() > 1 && ! $site)
@if ($schedule->works->isEmpty())<p class="empty">Təqvim qrafik təsdiqlənəndən sonra dolacaq.</p>
@else
<div class="head"><h2>{{ App\Support\Schedule\Workdays::MONTHS[$month->month] }} {{ $month->year }}</h2><div class="actions"><a class="btn quiet" href="{{ $to($month->copy()->subMonth()) }}">Əvvəlki ay</a><a class="btn quiet" href="{{ $to($month->copy()->addMonth()) }}">Növbəti ay</a></div></div>
@include('schedule.building')
<ol class="month">@foreach ($days as $one)<li class="{{ $one->isOff ? 'off' : '' }} {{ $one->works->isEmpty() ? 'none' : '' }} {{ $one->date->isToday() ? 'now' : '' }}" @if ($loop->first) style="--first:{{ $one->date->dayOfWeekIso }}" @endif><b>{{ $one->date->format('d') }}<span>.{{ $one->date->format('m') }}, {{ App\Support\Schedule\Workdays::DAYS[$one->date->dayOfWeekIso] }}</span></b>
@foreach ($one->works->take(4) as $work)<a class="{{ $work->isLate() ? 'loss' : '' }}" href="{{ route('schedule.show', $work->task->id) }}">@if ($several)<span class="code">{{ $work->task->line->site->code }}</span> @endif{{ $work->task->title }}</a>@endforeach
@if ($one->works->count() > 4)<a class="hint" href="{{ $to($month, $one->date) }}#gun">və daha {{ $one->works->count() - 4 }} iş</a>@endif</li>@endforeach</ol>
@if (collect($days)->every(fn ($one) => $one->works->isEmpty()))<p class="empty">Bu ay plan üzrə iş yoxdur.</p>@endif
<section id="gun"><h2>{{ $day ? $day->date->format('d.m.Y') : 'Günün işləri' }}</h2>
@if (! $day)<form class="filter one" method="get" action="#gun"><input type="hidden" name="gorunus" value="teqvim"><input type="hidden" name="ay" value="{{ $month->format('Y-m') }}">@if ($site)<input type="hidden" name="bina" value="{{ $site->code }}">@endif<select name="gun" aria-label="Gün">@foreach ($days as $one)@unless ($one->isOff)<option value="{{ $one->date->format('Y-m-d') }}" @selected($one->date->isToday())>{{ $one->date->format('d.m.Y') }}, {{ $one->works->count() }} iş</option>@endunless @endforeach</select><button class="btn quiet">Göstər</button></form>
@else
@php($number = App\Support\Schedule\Workdays::number($day->date))
@forelse ($day->works as $work)<a class="row" href="{{ route('schedule.show', $work->task->id) }}"><strong><span class="code">{{ $work->task->line->code() }}</span> {{ $work->task->title }}</strong>@php($today = $work->on($number))<span class="hint">{{ $today->isZero() ? 'İş davam edir' : 'Bu günün planı: '.qty($today)." {$work->task->line->unit}" }}<br>Məsul: {{ $work->task->responsible->full_name }}{{ $work->task->executor ? ", icraçı: {$work->task->executor}" : '' }}</span>@include('schedule.state', ['state' => $work->state()])</a>
@empty<p class="empty">{{ $day->isOff ? 'Bazar günü iş günü deyil.' : 'Bu gün plan üzrə iş yoxdur.' }}</p>@endforelse
<p style="margin-top:14px"><a href="{{ $to($month) }}">Bütün ay</a></p>@endif</section>
@endif
