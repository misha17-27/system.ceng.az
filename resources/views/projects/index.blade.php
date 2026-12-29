@extends('layout')
@section('title', 'Layihələr')
@section('content')
@include('partials.tabs')
<div class="head"><h1>Layihələr</h1>@can('edit-projects')<a class="btn" href="{{ route('projects.create') }}">Yeni layihə</a>@endcan</div>
<div class="cards">
@forelse ($cards as ['project' => $project, 'count' => $count, 'total' => $total])
  <a class="card" href="{{ route('projects.show', $project->id) }}">
    <span class="code">{{ $project->code }}</span><span class="tag {{ $project->status }}">{{ $project::STATUSES[$project->status] }}</span>
    <h2>{{ $project->name }}</h2>
    <p class="hint">{{ $project->customer->name }}</p>
    @can('see-estimates')<dl>
      <div><dt>Smeta</dt><dd>{{ $project->estimates->count() }}</dd></div>
      <div><dt>Mövqe</dt><dd>{{ $count }}</dd></div>
      @can('see-sale')<div><dt>Satış, AZN</dt><dd>{{ azn($total->sale) }}</dd></div>@endcan
      @can('see-costs')<div><dt>Plan mənfəəti, AZN</dt><dd>{{ azn($total->profit) }} @if ($total->incomplete)<span class="partial" title="Bəzi qiymətlər məlum deyil">natamam</span>@endif</dd></div>@endcan
    </dl>@endcan
  </a>
@empty
  @if ($projects->onFirstPage())<div class="empty"><h2>{{ $isFirst ? 'Hələ layihə yoxdur' : 'Sizə hələ layihə təyin edilməyib' }}</h2>
  @can('edit-projects')<p>{{ $isFirst ? 'İlk layihəni yaradın' : 'Şirkət rəhbərindən sizi layihəyə əlavə etməsini istəyin və ya yeni layihə yaradın' }}{{ auth()->user()->importsEstimates() ? ', sonra smetanı Excel-dən yükləyin' : '' }}.</p>
  @elsecan('manage-users')<p>{{ $isFirst ? 'Əməkdaşlara hesab açmaqdan başlayın.' : 'Əməkdaşların hesablarını öz bölməsində idarə edin.' }}</p><a class="btn" href="{{ route('users') }}">Əməkdaşlar</a>
  @else<p>Sizə layihə təyin ediləndə burada görünəcək.</p>@endcan</div>@endif
@endforelse
</div>
@include('partials.pages', ['list' => $projects])
@endsection
