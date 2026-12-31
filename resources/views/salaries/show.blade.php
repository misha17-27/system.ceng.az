@extends('layout')
@section('title', 'Maaşlar')
@section('content')
@php([$user, $sees, $can, $last] = [auth()->user(), auth()->user()->seesWages(), $edits && $list->canBeConfirmed(), $month->copy()->endOfMonth()->format('d.m.Y')])
<p class="crumb"><a href="{{ route('deals', $project->id) }}">Ustalar və texnika</a></p>
<div class="head"><div><h1>Maaşlar</h1><p style="margin:0"><strong>{{ $title }}</strong>@if ($list->workdays !== null), {{ $list->workdays }} iş günü@endif</p><p class="hint" style="margin:0">{{ $project->title() }}</p></div>
@if (count($months) > 1)<a class="btn quiet" href="#basqa-ay">Başqa ay</a>@endif</div>
@if ($errors->has('ticked*'))<p class="note error" role="alert">{{ collect($errors->get('ticked*'))->flatten()->first() }}</p>@endif
@if ($others && ! $project->isClosed())<p class="note warning">Təsdiqlənməyib: @foreach (array_slice($others, 0, 6) as $other)<a href="{{ route('salaries', [$project->id, 'ay' => substr($other, 0, 7)]) }}">{{ $months[substr($other, 0, 7)] }}</a>{{ $loop->last ? '' : ', ' }}@endforeach{{ count($others) > 6 ? ' və daha '.(count($others) - 6).' ay' : '' }}.</p>@endif
@if ($list->rows->isEmpty())<div class="empty"><h2>Bu ay maaşla və ya günlük işləyən yoxdur</h2>{{ $edits && $user->editsTerms() ? 'Aylıq maaşı və ya günlük haqqı olan adam üçün “Ustalar və texnika” səhifəsində razılaşma yazın.' : 'Kimin necə işlədiyi “Ustalar və texnika” səhifəsində yazılır.' }}</div>
@else
@php($says = implode(' ', array_filter([
    $list->isRunning() ? "{$title} hələ bitməyib: aylıq maaşlar {$last} tarixindən təsdiqlənir." : null,
    match (true) {
        $can && $list->isRunning() && $list->has('waiting') => '“Təsdiq gözləyir” yazılanları indi təsdiqləmək olar.',
        $can => ($sees ? 'Günləri və məbləğləri' : 'Günləri').' yoxlayın, sonra aşağıda “Hamısını təsdiqlə” düyməsini basın.',
        $list->has('waiting', 'unmarked', 'unpriced', 'later') => match (true) {
            $project->isClosed() => 'Layihə bağlıdır.',
            ! $edits => 'Maaşları layihə rəhbəri təsdiqləyir.',
            $list->tied() !== [] => 'Təsdiqləmək üçün əvvəlcə aşağıda “Qeyd olunmayan günlər” siyahısındakı günləri qeyd edin.',
            $list->lacksPrice() => 'Qiymət yazılandan sonra burada təsdiqləyə bilərsiniz.',
            default => null,
        },
        $list->has('confirmed') => 'Bu ay üçün hamı təsdiqlənib.',
        default => 'Bu ay hələ heç kimin günü qeyd olunmayıb.',
    },
])))
@if ($says !== '')<p>{{ $says }}</p>@endif
@if ($sees && $list->has('confirmed', 'waiting', 'unmarked', 'unpriced'))<dl class="sums small"><div><dt>Təsdiqlənib</dt><dd>{{ azn($list->sum('confirmed')) }} AZN</dd></div><div><dt>Təsdiq gözləyir</dt><dd>{{ azn($list->sum('waiting')) }} AZN @if ($list->isPart())<span class="partial">natamam</span>@endif</dd></div></dl>@endif
@if ($can)<form method="post" action="{{ route('salaries', [$project->id, 'ay' => $month->format('Y-m')]) }}">@csrf @include('partials.once') @include('partials.mark')@endif
<table class="grid"><thead><tr><th>Kim</th><th class="n">Gün</th>@if ($sees)<th class="n">Qiymət</th><th class="n">Məbləğ</th>@endif<th style="width:230px">Vəziyyət</th></tr></thead><tbody>
@foreach ($list->rows as $row)@include('salaries.row')@endforeach</tbody></table>
@if ($list->unmarked && ! $project->isClosed())@include('salaries.unmarked')@endif
@if ($can)@if ($list->isHelpedByTick())<div style="margin-top:20px"><label class="check"><input type="checkbox" name="unmarked" value="1" @checked(old('unmarked'))><span>Qeyd olunmayan günləri işlənmiş say</span></label><p class="hint">İşarə yalnız aylıq maaşlara aiddir. Qoymasanız, günü qeyd olunmayan aylıq maaşlar təsdiqlənmir, qalanları təsdiqlənir.</p></div>@endif
<div class="actions" style="margin-top:20px"><button class="btn">Hamısını təsdiqlə</button></div></form>@endif
@endif

@if (count($months) > 1)<section id="basqa-ay"><h2>Başqa ay</h2>
<form class="filter dates" method="get" action="{{ route('salaries', $project->id) }}">@include('partials.input', ['name' => 'ay', 'label' => 'Ay', 'options' => $months, 'value' => $month->format('Y-m')])<button class="btn quiet">Göstər</button></form></section>@endif
<div class="actions" style="margin-top:20px">@if (Route::has('payments.list') && $user->editsMoney())<a class="btn quiet" href="{{ route('payments.list', $project->id) }}">Siyahı ilə ödə</a>@endif
<a class="btn quiet" href="{{ route('attendance', $project->id) }}">Kim gəlib?</a>@can('edit-tasks')<a class="btn quiet" href="{{ route('days-off') }}">İstirahət günləri</a>@endcan</div>
<p class="hint">Bayram, məzuniyyət və xəstəlik günlərinə görə maaşdan heç nə çıxılmır.</p>
@endsection
