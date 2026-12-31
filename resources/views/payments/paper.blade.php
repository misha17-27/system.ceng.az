{{-- The paper of a payment, of a whole list or of the money of a customer. "paperNote": what else has to be known about it. --}}
@include('partials.input', ['name' => 'photo', 'label' => $label ?? 'Sənədin fotosu', 'type' => 'file', 'optional' => true, 'hint' => trim(($paperNote ?? '').' JPG, PNG və ya PDF, 10 MB-a qədər.'), 'extra' => ['accept' => 'image/jpeg,image/png,application/pdf']])
