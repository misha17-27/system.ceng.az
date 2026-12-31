@extends('layout')
@section('title', $report->title())
@section('content')
@php([$worked, $ready] = [$machines->filter(fn ($row) => $row->quantity !== null), $report->works->isNotEmpty() || filled($report->idle_reason) || $machines->contains(fn ($row) => $row->quantity !== null)])
<p class="crumb"><a href="{{ route('reports', $project->id) }}">{{ $project->title() }}, gündəlik hesabatlar</a></p>
<div class="head"><div><h1>{{ $report->title() }} {{ $report->site->name }}</h1><p class="hint">{{ $report->user->full_name }}@if ($report->sent_at), göndərib: {{ $report->sent_at->format('d.m.Y H:i') }}@endif @if ($report->approved_at)<br>Təsdiqləyib: {{ $report->approver->full_name }}, {{ $report->approved_at->format('d.m.Y H:i') }}@endif</p></div>@include('partials.status', ['status' => $report->status, 'names' => $report::STATUSES])</div>
@if ($report->status === 'returned')<p class="note warning">Geri qaytarılıb: {{ $report->return_reason }}@if ($edits)<br>Düzəldin və yenidən göndərin.@endif</p>
@elseif ($report->return_reason && $report->status === 'sent')<p class="note">Əvvəl geri qaytarılmışdı: {{ $report->return_reason }}</p>@endif
@if ($report->status === 'sent' && $report->user_id === auth()->id() && ! $approves && ! $project->isClosed())<p class="note">Hesabat yoxlanılır. Səhv görsəniz, {{ auth()->user()->approvesReports() ? 'şirkət' : 'layihə' }} rəhbərindən onu geri qaytarmağı xahiş edin: sonra düzəldib yenidən göndərəcəksiniz.</p>@endif
@if ($report->corrects)<p class="note">Bu, <a href="{{ route('reports.show', $report->corrects_id) }}">{{ $report->corrects->title() }}</a> hesabatının düzəlişidir. Səbəb: {{ $report->correction_reason }}@if ($report->status !== 'approved')<br>Təsdiqlənəndə köhnə hesabatı əvəz edəcək.@endif</p>@endif
@foreach ($report->corrections->where('status', '!=', 'draft') as $new)<p class="note {{ $new->status === 'approved' ? 'warning' : '' }}">{{ $new->status === 'approved' ? 'Bu hesabat düzəldilib və artıq hesaba alınmır.' : 'Bu hesabata düzəliş yazılıb.' }} <a href="{{ route('reports.show', $new->id) }}">Düzəlişə bax</a></p>@endforeach

<dl class="sums small"><div><dt>Hava</dt><dd>{{ $report::WEATHER[$report->weather] }}</dd></div><div><dt>İşçi sayı</dt><dd>{{ $report->workers }}</dd></div>
@if ($isKept)<div><dt>{{ $came === null ? 'Davamiyyət' : 'Davamiyyətdə' }}</dt><dd><a href="{{ route('attendance', [$project->id, 'gun' => $report->work_date->format('Y-m-d')]) }}">{{ $came === null ? 'hələ yazılmayıb' : "{$came} nəfər" }}</a></dd>@if ($came !== null && $came !== $report->workers)<span class="hint">bütün layihə üzrə</span>@endif</div> @endif
@if ($report->lost_hours)<div><dt>İtirilən saat</dt><dd>{{ qty($report->lost_hours) }}</dd></div>@endif</dl>
@if ($report->idle_reason)<p><strong>İş dayanıb:</strong> {{ $report->idle_reason }}</p>@endif
@if ($report->plan_tomorrow)<p class="lines"><strong>Sabah üçün plan:</strong> {{ $report->plan_tomorrow }}</p>@endif
@if ($edits)<p><a class="btn quiet" href="{{ route('reports.edit', $report->id) }}">Düzəliş et</a></p>@endif

<section id="isler"><div class="head"><h2>Görülən işlər</h2>@if ($edits)<a class="btn {{ $ready ? 'quiet' : '' }}" href="{{ route('reports.work', $report->id) }}">İş əlavə et</a>@endif</div>
@include('partials.said', ['at' => 'isler'])
@foreach ($errors->getBag('isler')->all() as $message)<p class="note error" role="alert">{{ $message }}</p>@endforeach
@if ($report->works->isEmpty())<p class="empty">{{ $edits ? 'Görülən işi seçin və həcmini yazın.' : 'Həmin gün iş görülməyib.' }}</p>@else
<table class="grid"><thead><tr><th>Kod</th><th>İş</th><th class="n">Görülüb</th>@if ($before !== null)<th class="n">Smetada</th><th class="n">Əvvəl görülüb</th><th class="n">Qalır</th>@endif @if ($edits)<th></th>@endif</tr></thead><tbody>
@foreach ($report->works as $work)@php($line = $work->line)
@php($left = $before === null ? null : $line->plan()->minus($before[$line->id] ?? 0)->minus($work->whole()))
@php($over = $work->over($before === null ? null : $before[$line->id] ?? 0))<tr>
<td class="code">{{ $line->code() }}</td>
<td class="what"><strong>{{ $line->name }}</strong><span class="hint">{{ $line->hint() }}</span>@if ($over->isPositive())<span class="tag preparing">Smetadan artıq: {{ qty($over) }} {{ $line->unit }}</span>@php([$loose, $next] = [$beyond[$line->id] ?? null, $following[$line->id] ?? null])
<span class="hint">{{ $beyond === null || $loose || $report->isReplaced() ? 'Artıq hissə ayrıca saxlanır, icra faizinə daxil olmur.' : 'Bu hissə indi smetanın həcminə sığır və icra faizinə daxildir.' }}</span>
@if ($next && $loose)<span>@if (auth()->user()->writesReports())Hesabatı düzəldin: artıq hissəni <span class="code">{{ $next->code() }}</span> mövqeyinə yazın.@else{{ 'Hesabat düzəldilməlidir: artıq hissə' }} <span class="code">{{ $next->code() }}</span> mövqeyinə yazılmalıdır.@endif</span>
@elseif ($next)<span>Bu mövqenin həcmi bitib, davamı @if ($edits)<a class="code" href="{{ route('reports.work', [$report->id, 'movqe' => $next->ref()]) }}">{{ $next->code() }}</a>@else<span class="code">{{ $next->code() }}</span>@endif. Artıq hissəni oraya yazın.</span>
@elseif ($loose)@include('changes.from', ['source' => $loose->source, 'change' => $loose->change, 'mayAsk' => $asks])@endif @endif
@foreach ($doers[$work->id] ?? [] as $about)@include('reports.done')@endforeach</td>
<td class="n" data-l="Görülüb"><strong>{{ qty($work->whole()) }} {{ $line->unit }}</strong></td>
@if ($before !== null)<td class="n" data-l="Smetada">{{ qty($line->plan()) }} {{ $line->unit }}</td><td class="n" data-l="Əvvəl görülüb">{{ qty($before[$line->id] ?? 0) }} {{ $line->unit }}</td><td class="n" data-l="Qalır">{{ qty(Brick\Math\BigDecimal::max($left, 0)) }} {{ $line->unit }}</td>@endif
@if ($edits)<td><div class="actions"><a class="btn quiet" href="{{ route('reports.work', [$report->id, 'movqe' => $line->ref()]) }}">Dəyiş</a><form method="post" action="{{ route('reports.remove', [$report->id, 'is', $work->id]) }}">@csrf @method('delete')<button class="btn quiet">Sil</button></form></div></td>@endif
</tr>@endforeach</tbody></table>@endif</section>

@if ($edits || $machines->isNotEmpty())<section id="texnika"><div class="head"><h2>Texnika</h2>@if ($edits)<a class="btn quiet" href="{{ $asksMachines || $machines->isNotEmpty() ? route('reports.machines', $report->id) : route('deals.machine', [$project->id, 'hesabat' => $report->id]) }}">{{ $asksMachines || $machines->isNotEmpty() ? 'Texnikanın vaxtını yaz' : 'Texnika gəldi' }}</a>@endif</div>
@include('partials.said', ['at' => 'texnika'])@php($whose = App\Support\Labour\Machines::owners($machines->pluck('deal')))
@if ($elsewhere)<p class="empty">Bu binada texnika yazılmayıb. @include('reports.elsewhere')</p>
@elseif ($machines->isEmpty())<p class="empty">{{ $asksMachines ? 'Ərazidə texnika var. İşləyibsə, vaxtını yazın.' : 'Bu gün ərazidə texnika yoxdur. Gəlibsə, “Texnika gəldi” düyməsini basın.' }}</p>@endif
@foreach ($machines as $id => $row)<div class="row"><strong><a href="{{ route('deals.show', $id) }}">{{ $row->deal->machine->title() }}</a></strong><span class="hint">{{ $whose[$id] }}@if ($row->deal->operator), operator: {{ $row->deal->operator }}@endif</span>
@if ($row->quantity === null)<span class="tag preparing">Yenidən yazın</span>@else<b>{{ qty($row->quantity) }} {{ $row->deal->unit }}</b>@endif</div>
@if ($row->others)<p class="note warning">Bu texnika üçün həmin gün artıq yazılıb: {{ App\Support\Report\MachineTime::said($row->others) }}. Eyni vaxtdırsa, hesabatı geri qaytarın: vaxt iki dəfə sayılar.</p>@endif @endforeach</section>@endif

<section id="materiallar"><div class="head"><h2>İstifadə olunan material</h2>@if ($edits)<a class="btn quiet" href="{{ route('reports.material', $report->id) }}">Material əlavə et</a>@endif</div>
@include('partials.said', ['at' => 'materiallar'])
@if ($errors->getBag('materiallar')->any())<div class="note error" role="alert">@foreach ($errors->getBag('materiallar')->all() as $message)<p>{{ $message }}</p>@endforeach<p>Anbardar materialı sahəyə versin, sonra təsdiqləyin. Səhv yazılıbsa, hesabatı geri qaytarın.</p></div>@endif
@if ($report->materials->isEmpty() && $direct->isEmpty())<p class="empty">{{ $edits ? 'Material istifadə olunubsa, onu da yazın.' : 'Material yazılmayıb.' }}</p>@else
<table class="grid"><thead><tr><th>Kod</th><th>Material</th><th class="n">İstifadə olunub</th>@if ($onSite !== null)<th class="n">Sahədə var</th>@endif @if ($edits)<th></th>@endif</tr></thead><tbody>
@foreach ($direct as $use)<tr><td class="code">{{ $use->item->code() }}</td><td class="what" colspan="{{ 2 + ($onSite !== null) + $edits }}"><a href="{{ $use->url() }}">{{ $use->text() }}</a>@if ($edits)<span class="hint">Qəbulda yazılıb, hesabata ikinci dəfə yazmayın.</span>@endif</td></tr>@endforeach
@foreach ($report->materials as $line)@php($item = $line->item())
@php($here = $onSite === null ? null : ($onSite["{$line->ref()}.{$line->owner}"] ?? Brick\Math\BigDecimal::zero()))<tr>
<td class="code">{{ $item->code() }}</td>
<td class="what">@include('partials.item')@if ($line->owner === 'customer')<span class="hint">Sifarişçinin materialı</span>@endif @if ($here?->isLessThan($line->quantity))<span class="tag preparing">Sahədə çatmır</span><span class="hint">Anbardar materialı sahəyə verməyincə hesabat təsdiqlənmir.</span>@endif</td>
<td class="n" data-l="İstifadə olunub"><strong>{{ qty($line->quantity) }} {{ $item->unit }}</strong></td>
@if ($here !== null)<td class="n" data-l="Sahədə var">{{ qty($here) }} {{ $item->unit }}</td>@endif
@if ($edits)<td><div class="actions"><a class="btn quiet" href="{{ route('reports.material', [$report->id, 'movqe' => $line->ref(), 'kimin' => $line->owner]) }}">Dəyiş</a><form method="post" action="{{ route('reports.remove', [$report->id, 'material', $line->id]) }}">@csrf @method('delete')<button class="btn quiet">Sil</button></form></div></td>@endif
</tr>@endforeach</tbody></table>@endif</section>

@if ($edits || $report->attachments->isNotEmpty())<section id="fotolar"><h2>Fotolar</h2>
@if ($edits && $report->corrects?->attachments()->exists())<p>Köhnə hesabatın fotoları orada qalır. Lazım olsa, yenilərini əlavə edin.</p>@endif
@include('partials.photos', ['photos' => $report->attachments, 'most' => $report::PHOTOS, 'add' => route('reports.photos', $report->id), 'remove' => fn ($photo) => route('reports.remove', [$report->id, 'foto', $photo->id])])</section>@endif

@if ($approves)@php([$told, $paid] = [collect($doers)->flatten(), $worked->contains(fn ($row) => ! $row->deal->isOwn() && $row->deal->kind !== 'fixed')])
@php($earns = implode(' və ', array_filter([$told->contains(fn ($about) => $about->done !== []) ? 'ustaların' : null, $paid ? 'texnikanın' : null])))
@if ($earns !== '')<p class="hint">Təsdiqlədikdə {{ $earns }} haqqı da hesablanacaq.</p>@endif
@if ($told->contains(fn ($about) => $about->unsaid !== null))<p class="hint">Kimin gördüyü yazılmayan iş var. Yazılması üçün hesabatı geri qaytarın və ya təsdiqləyib haqqı özünüz hesablayın.</p>@endif @endif
@if ($edits || $approves || $corrects)<div class="actions" style="margin-top:28px">
@if ($edits && $ready)<form method="post" action="{{ route('reports.send', $report->id) }}">@csrf<button class="btn">Hesabatı göndər</button></form>@endif
@if ($edits && $report->status === 'draft')@include('partials.danger', ['bag' => 'sil', 'action' => route('reports.drop', [$project->id, $report->id]), 'text' => 'Qaralamanı sil', 'question' => 'Yazdıqlarınız və fotolar silinəcək.', 'yes' => 'Bəli, sil', 'deletes' => true])@endif
@if ($approves)<form method="post" action="{{ route('reports.approve', $report->id) }}">@csrf<input type="hidden" name="version" value="{{ $approvalMark }}">@includeWhen($tells, 'reports.told')<button class="btn">Təsdiqlə</button></form>
@include('partials.danger', ['bag' => 'geri', 'action' => route('reports.back', $report->id), 'text' => 'Geri qaytar', 'question' => 'Nəyi düzəltmək lazımdır? Müəllif bunu görəcək.', 'yes' => 'Bəli, geri qaytar'])@endif
@if ($corrects)@include('partials.danger', ['bag' => 'yeni', 'action' => route('reports.correct', $report->id), 'text' => 'Düzəliş yaz', 'question' => 'Təsdiqlənmiş hesabat dəyişmir. Onun surəti açılacaq: səhvi düzəldib göndərəcəksiniz. Nə səhv olub?', 'yes' => 'Bəli, düzəliş yaz'])@endif
</div>@endif
@if ($tells && $report->status === 'approved')<section id="sifarisci"><h2>Sifarişçi üçün</h2>
@include('partials.said', ['at' => 'sifarisci'])
<form class="narrow left" method="post" action="{{ route('cabinet.note', [$project->id, $report->id]) }}">@csrf @include('partials.mark', ['version' => $noted]) @include('reports.told')<button class="btn quiet">Yadda saxla</button></form></section>@endif
@endsection
