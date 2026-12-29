{{-- What the person saw when the form was opened. A page that comes back with a mistake in a field still says that: nobody has told them yet what a colleague has changed since. When they are told, at the top of the page, the mark is the one of today. --}}
<input type="hidden" name="version" value="{{ $errors->any() && ! $errors->has('project') ? old('version', $version) : $version }}">
