@extends('layout')
@section('title', 'Ustalar və texnika')
@section('content')
@php([$user, $open] = [auth()->user(), ! $project->isClosed()])
{{-- Everybody has one main button here: whoever writes the terms, whoever marks the people at the gate, whoever pays. --}}
@php($main = match (true) { $user->editsTerms() => 'deals.create', $user->marksWorkers() => 'attendance', $user->editsMoney() => 'payments.list', default => null })
@php($buttons = collect(['deals.create' => ['Razılaşma yaz', $open && $user->editsTerms()], 'attendance' => ['Kim gəlib?', true], 'deals.machine' => ['Texnika gəldi', $open && $user->marksWorkers()], 'salaries' => ['Maaşlar', true], 'payments.list' => ['Siyahı ilə ödə', $user->editsMoney()]])
    ->filter(fn (array $button, string $name) => $button[1] && Route::has($name))->sortBy(fn (array $button, string $name) => $name !== $main))
<p class="crumb"><a href="{{ route('projects.show', $project->id) }}">{{ $project->title() }}</a></p>
<h1>Ustalar və texnika</h1>
@if ($buttons->isNotEmpty())<div class="actions" style="margin-bottom:20px">@foreach ($buttons as $name => [$text])<a class="btn {{ $name === $main ? '' : 'quiet' }}" href="{{ route($name, $project->id) }}">{{ $text }}</a>@endforeach</div>@endif
@include('deals.undone')
@if ($performers->isEmpty())<div class="empty"><h2>Hələ heç kimlə razılaşma yoxdur</h2>{{ match (true) { ! $open => 'Layihə bağlıdır.', $user->marksWorkers() && $buttons->has($main) => 'Yuxarıdakı düymə ilə başlayın.', default => 'Razılaşmanı layihə rəhbəri yazır.' } }}</div>
@else
{{-- The totals of the columns below. What an invoice has already is no debt to the master, so it is said here, too. --}}
@if ($user->seesWages())@php([$sum, $all] = [$wages->of($project->id), fn (string $what) => App\Support\Money\Debts::sum(array_column($wages->debts, $what))])<dl class="sums"><div><dt>Hesablanıb</dt><dd>{{ azn($all('accrued')) }} AZN @if ($sum->isPart)<span class="partial">natamam</span>@endif</dd>
@foreach (['deducted' => 'invoysdadır', 'held' => 'invoys bölünməyib'] as $what => $about)@if ($all($what)->isPositive())<span class="hint">{{ $about }}: {{ azn($all($what)) }}</span>@endif @endforeach</div><div><dt>Ödənilib</dt><dd>{{ azn($sum->paid) }} AZN</dd></div><div><dt>Borc</dt><dd>{{ azn($sum->debt) }} AZN</dd></div><div><dt>Artıq avans</dt><dd>{{ azn($sum->advance) }} AZN</dd></div></dl>
{{-- What this person can put right stands above. The rest is for others, and here it only explains the word. --}}
@php($others = $undone->filter(fn (App\Support\Labour\Undone $one) => $one->isPart() && (! $open || ! $one->isFor($user))))
@if ($others->isNotEmpty())<div class="note warning">Natamam hesab, çünki:<ul>@include('deals.reasons', ['reasons' => $others])</ul></div>@endif @endif
<section id="isleyenler" style="margin-top:20px"><h2>İşləyənlər</h2>
@if ($present->isEmpty())<p class="empty">İndi heç kim işləmir.</p>@else @include('deals.people', ['people' => $present])@endif</section>
@endif
@include('machines.here')
@if ($ended->isNotEmpty())<section id="bitenler"><h2>İşi bitənlər</h2>
@include('deals.people', ['people' => $ended])</section>@endif
@include('deals.unwritten')
@endsection
