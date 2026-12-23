<dl class="sums">
<div><dt>Satış dəyəri</dt><dd>{{ azn($total->sale) }} AZN</dd></div>
@can('see-costs')
<div><dt>Maya dəyəri</dt><dd>{{ azn($total->cost) }} AZN</dd></div>
<div><dt>Plan mənfəəti</dt><dd>{{ azn($total->profit) }} AZN</dd></div>
@endcan
</dl>
@can('see-costs')
@if ($total->incomplete)<p class="note warning">Natamam hesab: {{ $total->incomplete }} mövqenin alış və ya işçilik qiyməti məlum deyil. Bu mövqelər maya dəyərinə və mənfəətə daxil edilməyib.</p>@endif
@endcan
