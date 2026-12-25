{{-- Where the material goes, and how much of it. --}}
<table class="grid"><thead><tr><th>Bina</th><th>Smetada</th><th class="n">Miqdar</th></tr></thead><tbody>
@foreach ($approval->items as $row)@php($item = $row->item())<tr><td>{{ $row->site->code }} {{ $row->site->name }}</td><td class="what"><strong><span class="code">{{ $item->code() }}</span> {{ $item->name }}</strong></td><td class="n" data-l="Miqdar">{{ qty($row->quantity) }} {{ $item->unit }}</td></tr>@endforeach
@if ($approval->items->count() > 1)<tr><td colspan="2"><strong>Cəmi</strong></td><td class="n" data-l="Cəmi"><strong>{{ $approval->amount() }}</strong></td></tr>@endif</tbody></table>
