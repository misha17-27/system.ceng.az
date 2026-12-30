{{-- What of this line was used up the moment it came: all of it by a tick, a part of it or several buildings on a page of its own. --}}
@php($press = null)
@if ($line->uses->isNotEmpty())@php($press = 'Dəyiş')<input type="hidden" name="lines[{{ $line->id }}][uses]" value="{{ $line->usesMark() }}">{{ $line->usesText() }}
@elseif ($item->isApproved() || $line->used_up)@php($press = 'Bir hissəsi və ya binalar üzrə')
@if ($line->used_up || ! $project->shares($item))<input type="hidden" name="lines[{{ $line->id }}][used_up]" value="0">
<label class="check"><input type="checkbox" name="lines[{{ $line->id }}][used_up]" value="1" @checked(old("lines.{$line->id}.used_up", (string) (int) $line->used_up) === '1')> <span>Hamısı dərhal istifadə olunub</span></label>@endif
@else<span class="hint">Smeta mühəndisi bu materialı hələ təsdiqləməyib.</span>@endif
@if ($press)<div class="actions"><button class="btn quiet" name="action" value="uses-{{ $line->id }}">{{ $press }}</button></div>@endif
