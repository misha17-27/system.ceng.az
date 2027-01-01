<form class="find" action="{{ route('search') }}" role="search" @if (App\Support\Voice::ready()) data-voice="{{ route('search.voice') }}" data-token="{{ csrf_token() }}" @endif>
  <input type="search" name="q" value="{{ request()->routeIs('search') ? $query ?? '' : session('asked', '') }}" placeholder="Axtarış" aria-label="Bütün layihələrdə axtarış" maxlength="{{ App\Support\Search\Search::LENGTH }}" autocomplete="off">
  <button class="mic" type="button" title="Səslə axtar" aria-label="Səslə axtar" hidden><svg viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><rect x="9" y="3" width="6" height="11" rx="3"/><path d="M5 11a7 7 0 0 0 14 0M12 18v3"/></svg></button>
  <button class="btn quiet">Axtar</button>
  <p class="hint" role="status"></p>
</form>
<script src="{{ versioned('js/ses.js') }}" defer></script>
