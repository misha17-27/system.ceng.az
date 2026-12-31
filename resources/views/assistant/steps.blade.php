{{-- How to connect Claude. The names of its buttons are as they stand in that program. --}}
<div class="cards">
<div class="card"><h2>Kompüterdə</h2>
<ol><li>Claude proqramını quraşdırın: <a href="https://claude.com/download" target="_blank" rel="noopener">claude.com/download</a></li>
<li>Bu faylı yükləyin: <br><a class="btn quiet" href="{{ route('assistant.program') }}">Köməkçi faylı</a></li>
<li>Claude-da <b>Settings → Extensions</b> səhifəsini açın (orada yoxdursa: <b>Settings → Desktop app → Manage</b>) və faylı ora atın. <b>Install</b> basın.</li>
<li>Açarı yapışdırın və yadda saxlayın.</li>
<li>Claude-da yeni söhbət açın (adi söhbət, Code yox) və orada soruşun: «CENG tikinti sistemində hansı layihələr var?» İlk sualda Claude icazə istəyəcək, icazə verin.</li></ol>
@unless (request()->isSecure())<p class="hint">Claude cavab alsın deyə, bu sistem kompüterdə açıq olmalıdır.</p>@endunless</div>
<div class="card"><h2>Telefonda</h2>
@if (request()->isSecure())<ol><li>Bu səhifəni açın: <a href="https://claude.ai/customize/connectors" target="_blank" rel="noopener">claude.ai/customize/connectors</a></li>
<li><b>Add → Add custom connector</b> basın və bu ünvanı yazın: <span class="secret">{{ route('mcp') }}</span></li>
<li><b>API key</b> seçin, açarı yapışdırın, <b>Add</b> basın.</li>
<li>Telefonda Claude tətbiqini açın və soruşun.</li></ol>
@else<p>Telefon üçün bu sistem internetdə, öz ünvanı ilə açılmalıdır. Hazırda o, internetdə deyil.</p>@endif
<p class="hint">Claude rus və türk dillərində danışığı başa düşür. Azərbaycan dilində yazı ilə soruşun.</p></div>
</div>
<p class="note">Saytın yuxarısındakı axtarış Claude ilə bağlı deyil. O, sualları başa düşmür: ad, marka, kod və ya nömrə tapır.</p>
