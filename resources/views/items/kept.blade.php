{{-- Of what lies in the store a part may be kept for others: whoever asks for this material does not get it. --}}
<p class="hint">Anbarda {{ qty($kept->stock->at('stock')) }} {{ $item->unit }}. {{ $kept->told($project, isShared: $project->shares($item)) }}</p>
