@php($said = fn (array $plan) => qty($plan[0])." {$change['unit']}, ".App\Models\ScheduleTask::days($plan[1], $plan[2]))
@if ($change['was'] === null)Yeni iş: {{ $said($change['now']) }}@elseif ($change['now'] === null)Çıxarılıb: {{ $said($change['was']) }}@else{{ $said($change['was']) }} → {{ $said($change['now']) }}@endif
