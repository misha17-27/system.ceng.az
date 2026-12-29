{{-- What of this line was used up the moment it came: all of it by a tick, a part of it or several buildings on a page of its own. --}}
@if ($line->uses->isNotEmpty())<input type="hidden" name="lines[{{ $line->id }}][uses]" value="{{ $line->usesMark() }}">
<span class="hint">Dərhal istifadə olunub: {{ $line->usesText() }}</span><button class="btn quiet" name="action" value="uses-{{ $line->id }}">Dəyiş</button>
@elseif ($item->isApproved() || $line->used_up)
@if ($line->used_up || ! $project->shares($item))<input type="hidden" name="lines[{{ $line->id }}][used_up]" value="0">
<label class="check"><input type="checkbox" name="lines[{{ $line->id }}][used_up]" value="1" @checked(old("lines.{$line->id}.used_up", (string) (int) $line->used_up) === '1')> <span>Hamısı dərhal istifadə olunub</span></label>@endif
<button class="btn quiet" name="action" value="uses-{{ $line->id }}">Bir hissəsi və ya binalar üzrə</button>@endif
