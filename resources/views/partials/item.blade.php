<strong>{{ $item->name }}</strong><span class="hint">{{ $item->hint() }}</span>@unless ($item->isApproved())<span class="tag preparing plain">yoxlama gözləyir</span>@endunless
