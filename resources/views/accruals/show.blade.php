@extends('layout')
@section('title', $accrual->title())
@section('content')
@php($quantity = $deal::QUANTITIES[$deal->kind] ?? null)
<p class="crumb"><a href="{{ route('deals.show', $deal->id) }}">{{ $deal->said() }}</a></p>
<div class="head"><div><h1>{{ $accrual->title() }}</h1><p class="hint"><a href="{{ route('projects.show', $project->id) }}">{{ $project->title() }}</a></p></div>@include('partials.status', ['status' => $accrual->status, 'names' => $accrual::STATUSES])</div>
@if ($accrual->status === 'refused')<p class="note warning">Rədd edilib. Səbəb: {{ $accrual->decide_reason }}</p>
@elseif ($accrual->status === 'cancelled')<p class="note warning">Ləğv edilib. Səbəb: {{ $accrual->cancel_reason }}</p>
@elseif ($accrual->status === 'withdrawn')<p class="note">Geri götürülüb, hesaba alınmır.</p>
@elseif ($accrual->status === 'waiting')<p class="note">@if (! $open)Layihə bağlanıb, bu hesablama təsdiqlənməyib.@elseif ($decides)Yoxlayın və təsdiqləyin. Təsdiqlənənə qədər borca daxil olmur.@else{{ $accrual->user->approvesReports() ? 'Şirkət' : 'Layihə' }} rəhbərinin qərarı gözlənilir. Təsdiqlənənə qədər borca daxil olmur.@endif</p>@endif
@if ($beside)<p class="note warning">Bu texnika üçün həmin gün artıq yazılıb: {{ App\Support\Report\MachineTime::said($beside) }}. Eyni vaxtdırsa, bu hesablamanı təsdiqləməyin: haqq iki dəfə sayılar.</p>@endif
<dl class="facts"><div><dt>Kim</dt><dd><a href="{{ route('performers.show', $deal->performer_id) }}">{{ $deal->performer->name }}</a></dd></div><div><dt>{{ $deal->machine_id ? 'Texnika' : 'Nə iş görür?' }}</dt><dd>{{ $deal->work() }}</dd></div>
<div><dt>Nə üçün</dt><dd>{{ $accrual->about() }}</dd></div>
@if ($quantity && $accrual->quantity !== null)<div><dt>{{ $quantity }}</dt><dd>{{ qty($accrual->quantity) }}@if ($deal->unit) {{ $deal->unit }}@endif @if ($accrual->month_days) <span class="hint">ayda {{ $accrual->month_days }} gündən</span>@endif</dd></div>@endif
@if ($sees)@if ($accrual->price !== null && $deal->kind !== 'fixed')<div><dt>Qiymət</dt><dd>{{ $deal->per() }} {{ price($accrual->price) }} AZN</dd></div>@endif
<div><dt>Məbləğ</dt><dd>@if ($accrual->amount === null)<span class="unknown">{{ $accrual::UNPRICED }}</span> <span class="hint">qiymət hələ yazılmayıb</span>@else<strong>{{ azn($accrual->amount) }} AZN</strong>@endif</dd></div>@endif
@if ($accrual->report)<div><dt>Haradandır?</dt><dd>@can('see-reports')<a href="{{ route('reports.show', $accrual->report_id) }}">{{ $accrual->report->title() }}</a>@else Gündəlik hesabat təsdiqlənəndə yazılıb @endcan</dd></div>@endif
@if ($accrual->note)<div><dt>Qeyd</dt><dd class="lines">{{ $accrual->note }}</dd></div>@endif
<div><dt>Yazdı</dt><dd class="lines">{{ $accrual->user->full_name }}, {{ $accrual->created_at->format('d.m.Y') }}</dd></div>
@if ($accrual->decider && ($accrual->decided_by !== $accrual->user_id || $accrual->status === 'refused'))<div><dt>{{ $accrual->status === 'refused' ? 'Rədd etdi' : 'Təsdiqlədi' }}</dt><dd class="lines">{{ $accrual->decider->full_name }}, {{ $accrual->decided_at->format('d.m.Y') }}</dd></div>@endif
@if ($accrual->canceller)<div><dt>Ləğv etdi</dt><dd class="lines">{{ $accrual->canceller->full_name }}, {{ $accrual->cancelled_at->format('d.m.Y') }}</dd></div>@endif</dl>
@if ($decides)<form class="narrow left" style="margin-bottom:12px" method="post" action="{{ route('accruals.confirm', $accrual->id) }}">@csrf @include('partials.mark')<button class="btn wide">Təsdiqlə</button></form>@endif
@if ($decides || $withdraws || $cancels)<div class="actions">
@if ($decides)@include('partials.danger', ['bag' => 'imtina', 'action' => route('accruals.refuse', $accrual->id), 'text' => 'Rədd et', 'question' => 'Haqq hesablanmayacaq. Səbəbi bunu yazan əməkdaş və həcmləri görən hər kəs oxuyacaq, məbləğ yazmayın.', 'yes' => 'Bəli, rədd et'])@endif
@if ($withdraws)@include('partials.danger', ['bag' => 'geri', 'action' => route('accruals.withdraw', $accrual->id), 'text' => 'Geri götür', 'question' => 'Səhv yazılıb? Hesablama geri götürüləcək, sonra yenidən yaza bilərsiniz.', 'yes' => 'Bəli, geri götür', 'noReason' => true])@endif
@if ($cancels)@include('partials.danger', ['bag' => 'legv', 'action' => route('accruals.cancel', $accrual->id), 'text' => 'Hesablamanı ləğv et', 'question' => 'Bu haqq sayılmayacaq. Ona görə ödəniş edilibsə, həmin pul avans olacaq. Səbəbi həcmləri görən hər kəs oxuyacaq, məbləğ yazmayın.', 'yes' => 'Bəli, ləğv et'])@endif</div>@endif
@if ($rest !== null && ($shares->isNotEmpty() || $divides))<section id="bolgu"><h2>Hansı işlərə aiddir?</h2>
@if ($shares->isEmpty())<p class="hint">Bu haqq hələ bölünməyib. İstəsəniz, onu smetanın işləri və binalar arasında bölün: hər işin neçəyə başa gəldiyi görünəcək.</p>@else
@foreach ($shares as $share)<div class="row"><strong>@if ($share->line)<span class="code">{{ $share->line->code() }}</span> {{ $share->line->name }}@else<span class="code">{{ $share->site->code }}</span> {{ $share->site->name }}@endif</strong><span></span><b>{{ azn($share->amount) }} AZN</b></div>@endforeach
@if ($rest->isPositive())<div class="row"><strong>{{ $shares->first()::REST }}</strong><span></span><b>{{ azn($rest) }} AZN</b></div>@endif @endif
@if ($divides)<p style="margin-top:14px"><a class="btn quiet" href="{{ route('accruals.divide', $accrual->id) }}">Smeta sətirlərinə böl</a></p>@endif</section>@endif
@endsection
