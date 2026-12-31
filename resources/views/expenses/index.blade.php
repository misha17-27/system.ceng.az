@extends('layout')
@section('title', 'Əlavə xərclər')
@section('content')
@php($priced = auth()->user()->seesOrderPrices())
@include('partials.tabs')
<div class="head"><h1>Əlavə xərclər</h1>@can('edit-money')<a class="btn" href="{{ route('expenses.create') }}">Yeni xərc</a>@endcan</div>
<p class="hint">Təchizatçı invoysu olmayan xərclər: nəqliyyat, rabitə, birdəfəlik iş və başqaları.@can('edit-money') Layihədə işləyən ustaya və ya texnikanın sahibinə verilən pul buraya yazılmır: <a href="{{ route('payments.create') }}">ona ödəniş yaz</a>.@endcan</p>
<form class="filter" method="get" role="search">
  <input name="q" value="{{ $query }}" placeholder="Kimə, kateqoriya, layihə və ya tarix" aria-label="Axtarış">
  <select name="hal" aria-label="Vəziyyət">@foreach (App\Http\Controllers\ExpenseController::FILTERS as $key => $name)<option value="{{ $key }}" @selected($key === $chosen)>{{ $name }}</option>@endforeach</select>
  <button class="btn @can('edit-money') quiet @endcan">Axtar</button>@if ($query !== '' || $chosen !== '')<a class="btn quiet" href="{{ route('expenses') }}">Təmizlə</a>@endif
</form>
<div>@forelse ($expenses as $row)@php($expense = $row['expense'])<a class="row" href="{{ route('expenses.show', $expense->id) }}"><strong>{{ $expense->category->name }}, {{ $expense->payee }}</strong><span class="hint">{{ collect([
  $expense->spent_on->format('d.m.Y'), $expense->project->title(),
  $priced ? 'məbləğ: '.azn($expense->amount).' AZN' : null,
  $priced && $row['state'] === 'part' ? 'qalıb: '.azn($row['left']).' AZN' : null,
])->filter()->implode(', ') }}</span>@include('partials.status', ['status' => $row['state'], 'names' => $expense::STATUSES])</a>
@empty<p class="empty">{{ $query !== '' || $chosen !== '' ? 'Uyğun xərc tapılmadı.' : 'Hələ xərc yazılmayıb.' }}</p>@endforelse</div>
@include('partials.pages', ['list' => $expenses])
@can('direct')<section id="kateqoriya"><h2>Yeni kateqoriya</h2>@include('partials.said', ['at' => 'kateqoriya'])<form class="narrow left" method="post" action="{{ route('expenses.category') }}">@csrf
@include('partials.input', ['name' => 'name', 'label' => 'Kateqoriyanın adı', 'hint' => 'Siyahıda olmayan xərc növü. Məsələn: Sığorta', 'extra' => ['maxlength' => 100]])
@include('partials.input', ['name' => 'covers', 'label' => 'Nəyə aiddir?', 'options' => $kinds = ['' => App\Models\ExpenseCategory::ORDINARY] + App\Models\ExpenseCategory::COVERS, 'hint' => 'Pul ustaya, briqadaya və ya podratçıya verilirsə, sistem soruşacaq: “Bu pul kimin üçündür?” Yanacaq, operator və ya nəqliyyat texnikanın icarə qiymətinə daxildirsə, sistem bunu xatırladacaq.'])<button class="btn quiet">Əlavə et</button></form>
<details class="more" style="margin-top:24px" @if ($errors->hasAny(['category_id', 'new_name'])) open @endif><summary class="btn quiet">Kateqoriyanın adını dəyiş</summary>
<form class="narrow left" method="post" action="{{ route('expenses.category') }}">@csrf @method('put')
@include('partials.input', ['name' => 'category_id', 'label' => 'Hansı kateqoriya?', 'options' => ['' => 'Seçin'] + $categories])
@include('partials.input', ['name' => 'new_name', 'label' => 'Yeni adı', 'hint' => 'Əvvəlki xərclər də bu adla görünəcək.', 'extra' => ['maxlength' => 100]])<button class="btn quiet">Yadda saxla</button></form></details>
<details class="more" @if ($errors->hasAny(['project', 'rows', 'rows.*'])) open @endif><summary class="btn quiet">Kateqoriyalar nəyə aiddir?</summary>
<form class="narrow left" method="post" action="{{ route('expenses.covers') }}">@csrf @method('put') @include('partials.mark', ['version' => seen($covers)])
@foreach ($covers as $id => $about)@include('partials.input', ['name' => "rows.{$id}", 'label' => $categories[$id], 'value' => $about, 'options' => $kinds])@endforeach
<button class="btn quiet">Yadda saxla</button></form></details></section>@endcan
@endsection
