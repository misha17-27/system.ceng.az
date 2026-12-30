{{-- Whether the customer gets this file with the sheet. What was opened before stays open. --}}
@if ($file->visible_to_customer)<span class="tag active plain">Sifarişçi görür</span>
@else<label class="check"><input type="checkbox" name="ticked[]" value="{{ $file->id }}" @checked(in_array((string) $file->id, array_map(strval(...), (array) old('ticked', [])), true))> Sifarişçi görsün</label>@endif
