{{-- What the customer has agreed to, right beside what has come: whoever receives it compares the two. --}}
@php($product = $approval->product())
@php($chosen = (int) old("lines.{$line->id}.agreed", $line->approval_id) === $approval->id ? old("lines.{$line->id}.fits", $line->fits === null ? null : (string) (int) $line->fits) : null)
<fieldset class="field fits @error("lines.{$line->id}.fits") bad @enderror"><legend>Sifarişçinin təsdiqlədiyi: {{ $product->label() }}</legend><input type="hidden" name="lines[{{ $line->id }}][agreed]" value="{{ $approval->id }}">
@foreach ($product->facts() as $name => $value)@continue(in_array($name, ['Marka', 'Model', 'Rəng', 'Ölçü'], true))<span class="hint">{{ $name }}: {{ $value }}</span>@endforeach
@if ($product->photos()->isNotEmpty())<ul class="album">@foreach ($product->photos()->take(2) as $photo)<li><a href="{{ route('files.show', $photo->id) }}" target="_blank" rel="noopener"><img src="{{ route('files.tile', $photo->id) }}" alt="{{ $product->label() }}, foto {{ $loop->iteration }}" loading="lazy"></a></li>@endforeach</ul>@endif
<label class="check"><input type="radio" name="lines[{{ $line->id }}][fits]" value="1" @checked($chosen === '1')> Gələn material budur</label>
<label class="check"><input type="radio" name="lines[{{ $line->id }}][fits]" value="0" @checked($chosen === '0')> Başqa materialdır</label>
@error("lines.{$line->id}.fits")<p class="wrong" role="alert">{{ $message }}</p>@enderror
<div class="misfit">@include('partials.cell', ['key' => "lines.{$line->id}.misfit", 'label' => 'Nə ilə fərqlənir?', 'value' => $line->misfit, 'number' => false, 'most' => 300])</div></fieldset>
