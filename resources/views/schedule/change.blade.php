@php($said = fn (array $plan) => qty($plan[0])." {$change['unit']}, ".date('d.m.Y', strtotime($plan[1])).' – '.date('d.m.Y', strtotime($plan[2])))
@if ($change['was'] === null)Yeni iş: {{ $said($change['now']) }}@elseif ($change['now'] === null)Çıxarılıb: {{ $said($change['was']) }}@else{{ $said($change['was']) }} → {{ $said($change['now']) }}@endif
