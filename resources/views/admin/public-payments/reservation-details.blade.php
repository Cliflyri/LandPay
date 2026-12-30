@if($payment->reservation)
<h2>Property reservation</h2>
<p>{{ $payment->reservation['description'] }}<br>
Listing ID: {{ $payment->reservation['property_id'] }}<br>
Parcel/APN: {{ $payment->reservation['parcel'] }}<br>
Purchase option: {{ $payment->reservation['purchase_option'] === 'cash' ? 'Cash purchase' : 'Payment plan' }}<br>
Purchase price: {{ \App\Support\Money::format($payment->reservation['price']) }}<br>
Down payment: {{ \App\Support\Money::format($payment->reservation['down_payment']) }}<br>
Document fee: {{ \App\Support\Money::format($payment->reservation['document_fee']) }}</p>
@endif
