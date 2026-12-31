@extends('layout')
@section('title', 'Kim gəlib?')
@section('content')
@php([$user, $days] = [auth()->user(), App\Support\Schedule\Workdays::DAYS])
<p class="crumb"><a href="{{ route('projects.show', $project->id) }}">{{ $project->title() }}</a></p>
<div class="head"><div><h1>Kim gəlib?</h1>@if ($sheet)<p style="margin:0"><strong>{{ $day->isToday() ? 'Bu gün, ' : '' }}{{ $day->format('d.m.Y') }}, {{ $days[$day->dayOfWeekIso] }}</strong></p>@endif</div>
@if ($sheet)<a class="btn quiet" href="#basqa-gun">Başqa gün</a>@endif</div>
@if ($sheet)
@unless ($day->isToday())<p class="note warning">Bu, keçmiş gündür. <a href="{{ route('attendance', $project->id) }}">Bu günə keç</a></p>@endunless
@if ($unsaid->isNotEmpty() && ! $project->isClosed())<p class="note warning">Hələ qeyd olunmayıb: {{ $unsaid->implode(', ') }}.@if ($edits) {{ $unsaid->count() === 1 ? 'Onu' : 'Onları' }} da qeyd edin və günü yadda saxlayın.@endif</p>@endif
{{-- It asks for no more than can be done: some are on leave or elsewhere, of a crew a number is wanted, and a day that is paid for does not change. --}}
@php([$open, $isChosen] = [$sheet->rows->whereNull('closed'), fn ($row) => ! $row->counts && $row->suggested !== null])
@if ($sheet->rows->isNotEmpty())<p>{{ match (true) {
    $isAll && $edits && $open->isNotEmpty() => implode(' ', array_filter([
        $open->contains('counts', false) ? '“Gəlib” seçilib, amma hələ yadda saxlanılmayıb. Gəlməyəni və yarım gün işləyəni dəyişin.' : null,
        $open->contains('counts', true) ? '“Neçə nəfər gəlib?” xanasındakı sayı yoxlayın, boşdursa, yazın.' : null,
        'Sonra aşağıda “Günü yadda saxla” düyməsini basın.',
    ])),
    $sheet->count !== null => "Yadda saxlanılıb: {$sheet->count} nəfər gəlib.".($edits && $open->isNotEmpty() ? ' Səhv varsa, dəyişin və yenidən yadda saxlayın.' : ''),
    ! $edits || $open->isEmpty() => trim("{$sheet->rest} Bu gün üçün hələ heç kim qeyd olunmayıb."),
    $sheet->rest !== null => "{$sheet->rest} Kim işləyibsə, onu qeyd edin.".($offersAll ? ' Hamı işləyibsə, “Hamı gəlib” düyməsini basın.' : ''),
    $sheet->rows->every($isChosen) => 'Hamı üçün “Gəlib” seçilib. Gəlməyəni və yarım gün işləyəni dəyişin, sonra aşağıda “Günü yadda saxla” düyməsini basın.',
    default => implode(' ', array_filter([
        $open->contains($isChosen) ? '“Gəlib” seçilmiş adamları yoxlayın: gəlməyəni və yarım gün işləyəni dəyişin.' : ($open->contains('counts', false) ? 'Kim işləyibsə, onu qeyd edin.' : null),
        $open->contains('counts', true) ? '“Neçə nəfər gəlib?” xanasına sayı yazın.' : null,
        'Sonra aşağıda “Günü yadda saxla” düyməsini basın.',
    ])),
} }}</p>@endif
@if ($edits && $offersAll)<div class="actions" style="margin-bottom:14px"><a class="btn quiet" href="{{ route('attendance', [$project->id, 'gun' => $day->format('Y-m-d'), 'hami' => 1]) }}">Hamı gəlib</a></div>@endif
@if ($edits)<form method="post" action="{{ route('attendance', [$project->id, 'gun' => $day->format('Y-m-d')]) }}">@csrf @include('partials.once') @include('partials.mark', ['version' => $sheet->version])@endif
@if ($sheet->rows->isEmpty())<div class="empty"><h2>Siyahıda heç kim yoxdur</h2>{{ $edits ? 'Gələn adamı “Siyahıda yoxdur” düyməsi ilə yazın.' : ($project->isClosed() ? 'Layihə bağlıdır.' : 'Gələnləri iş icraçısı və ya layihə rəhbəri yazır.') }}</div>@endif
{{-- On a Sunday everybody has a fourth answer. Where there is room, all of them stand in one line, or the list would be twice as long. --}}
@php($hasFourth = $edits && $sheet->rows->contains(fn ($row) => ! $row->counts && ! $row->closed && ($row->suggested === null || $sheet->rest !== null)))
@foreach ($lists as $heading => $rows)@if ($heading !== '')<h2 style="margin-top:24px">{{ $heading }}</h2>@endif
<table class="grid"><thead><tr><th style="width:32%">Kim</th><th>Nə iş görür?</th><th style="width:{{ $hasFourth ? 'clamp(346px,38.5vw,490px)' : '346px' }}">Gəlib?</th></tr></thead><tbody>
@foreach ($rows as $id => $row)@include('attendance.row')@endforeach</tbody></table>@endforeach
@if ($edits)@include('attendance.gate')
<div class="actions" style="margin-top:20px"><button class="btn">Günü yadda saxla</button></div>
@if ($sheet->rows->isNotEmpty())@include('attendance.left')@endif</form>
<section id="texnika"><h2>Texnika</h2><p class="hint">Ekskavator, kran və başqa texnika gəlibsə, onu ayrıca yazın.@if ($sheet->count === null && $sheet->rows->isNotEmpty()) Əvvəlcə yuxarıda günü yadda saxlayın.@endif</p>
<div class="actions"><a class="btn quiet" href="{{ route('deals.machine', [$project->id, ...$day->isToday() ? [] : ['gun' => $day->format('Y-m-d')]]) }}">Texnika gəldi</a></div></section>@endif
@endif

<section id="basqa-gun"><h2>Başqa gün</h2>
<form class="filter dates" method="get" action="{{ route('attendance', $project->id) }}">@include('partials.input', ['name' => 'gun', 'label' => 'Tarix', 'type' => 'date', 'value' => $typed, 'extra' => ['max' => today()->format('Y-m-d')]])<button class="btn quiet">Göstər</button></form>
@if ($sheet)<div class="actions">@foreach (['Əvvəlki gün' => $day->copy()->subDay(), 'Növbəti gün' => $day->copy()->addDay()] as $which => $other)@unless ($other->isFuture())<a class="btn quiet" href="{{ route('attendance', [$project->id, 'gun' => $other->format('Y-m-d')]) }}">{{ $which }}: {{ $other->format('d.m.Y') }}</a>@endunless @endforeach</div>@endif
@can('edit-tasks')@if (Route::has('days-off'))<p class="hint">Bayramı, məzuniyyəti və xəstəliyi <a href="{{ route('days-off') }}">İstirahət günləri</a> səhifəsində yazın.</p>@endif @endcan</section>
@endsection
