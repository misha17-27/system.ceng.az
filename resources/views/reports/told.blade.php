{{-- What the customer sees of this report: asked with its approval, and later on its page. --}}
<label class="check"><input type="checkbox" name="visible" value="1" @checked(old('version') !== null ? old('visible') : $report->visible_to_customer)> Sifarişçi görsün</label>
@include('partials.input', ['name' => 'customer_note', 'label' => 'Sifarişçi üçün şərh', 'value' => $report->customer_note, 'optional' => true, 'textRows' => 3, 'hint' => 'Sifarişçi bunu hesabatla birlikdə oxuyur. Fotoları ona ayrıca açmaq lazımdır.', 'extra' => ['maxlength' => $report::NOTE]])
