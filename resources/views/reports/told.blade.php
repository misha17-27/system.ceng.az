{{-- What the customer sees of this report: asked with its approval, and later on its page. A correction begins with what stands in the old report. --}}
@php($now = $report->status === 'approved' ? $report : $report->corrects ?? $report)
<label class="check"><input type="checkbox" name="visible" value="1" @checked(old('version') !== null ? old('visible') : $now->visible_to_customer)> Sifarişçi görsün</label>
@include('partials.input', ['name' => 'customer_note', 'label' => 'Sifarişçi üçün şərh', 'value' => $now->customer_note, 'optional' => true, 'textRows' => 3, 'hint' => 'Sifarişçi bunu hesabatla birlikdə oxuyur. Fotoları ona ayrıca açmaq lazımdır.', 'extra' => ['maxlength' => $report::NOTE]])
