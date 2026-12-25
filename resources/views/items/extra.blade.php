<p>Səbəb: {{ $extra->reason }}</p><p class="hint">{{ $extra->parent ? "Əsas material: {$extra->parent->code()} {$extra->parent->name}" : 'Ayrıca material' }}. Yazdı: {{ $extra->user->full_name }}</p>
