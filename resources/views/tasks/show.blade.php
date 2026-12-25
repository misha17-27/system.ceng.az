@extends('layout')
@section('title', $task->title)
@section('content')
@php($mine = $task->assignee_id === auth()->id())
<p class="crumb"><a href="{{ route('tasks') }}">Tapşırıqlar</a></p>
<div class="head"><div><h1>{{ $task->title }}</h1><p class="hint"><a href="{{ route('projects.show', $project->id) }}">{{ $project->title() }}</a>, {{ $task->site->code }} {{ $task->site->name }}</p></div>@include('partials.status', ['status' => $task->state(), 'names' => $task::STATUSES])</div>
<dl class="sums"><div><dt>Kim edəcək</dt><dd>{{ $task->assignee->full_name }}@unless ($task->assignee->is_active), deaktiv @endunless</dd></div><div><dt>Son tarix</dt><dd class="{{ $task->state() === 'late' ? 'loss' : '' }}">{{ $task->due_on->format('d.m.Y') }}</dd></div>
@if ($task->done_at)<div><dt>Yerinə yetirilib</dt><dd>{{ $task->done_at->format('d.m.Y') }}</dd></div>@endif</dl>
@if ($task->comment)<p class="lines">{{ $task->comment }}</p>@endif
<p class="hint">Tapşırığı verib: {{ $task->user->full_name }}, {{ $task->created_at->format('d.m.Y') }}</p>
@if ($task->answer)<p class="note lines">{{ $task->answer }}</p>@endif
@if ($task->status === 'cancelled')<p class="note warning">Ləğv edilib. Səbəb: {{ $task->cancel_reason }}</p>
@elseif ($task->isOpen() && $task->cancel_reason)<p class="note warning">Yenidən açılıb. Səbəb: {{ $task->cancel_reason }}</p>@endif
@if ($moves)<form class="narrow left" style="margin-top:24px" method="post" action="{{ route('tasks.move', $task->id) }}">@csrf
@include('partials.input', ['name' => 'answer', 'label' => 'İş necə getdi?', 'textRows' => 3, 'optional' => true, 'extra' => ['maxlength' => 1000]])
<div class="actions"><button class="btn" name="action" value="done">{{ $mine ? 'İşi bitirdim' : 'İş görülüb' }}</button>@if ($mine && $task->status === 'new')<button class="btn quiet" name="action" value="start" formnovalidate>İşə başladım</button>@endif</div></form>@endif
@if ($edits && $task->status !== 'cancelled')<div class="actions">
@if ($task->isOpen())<a class="btn quiet" href="{{ route('tasks.edit', $task->id) }}">Düzəliş et</a>
@include('partials.danger', ['bag' => 'legv', 'action' => route('tasks.cancel', $task->id), 'text' => 'Ləğv et', 'question' => 'Tapşırıq bağlanacaq və əməkdaş onu etməyəcək. Niyə ləğv edirsiniz?', 'yes' => 'Bəli, ləğv et', 'mark' => $version])
@else @include('partials.danger', ['bag' => 'ac', 'action' => route('tasks.reopen', $task->id), 'text' => 'Yenidən aç', 'question' => 'İş əslində bitməyibsə, tapşırıq əməkdaşa qayıdacaq. Nə çatmır?', 'yes' => 'Bəli, yenidən aç', 'mark' => $version])@endif</div>@endif
@endsection
