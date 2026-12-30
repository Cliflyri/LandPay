{{-- Customer receipt template. Keep internal notes, admin links and system names out of this file. --}}
<!doctype html><html lang="en"><body>
<h1>Payment received</h1>
<p>Thank you, {{ $payment->payer_name }}. Your payment to MohaveDeals was received.</p>
@if($payment->reservation)
<p>{{ $payment->reservation['description'] }}<br>
Listing #{{ $payment->reservation['property_id'] }} &middot; Parcel {{ $payment->reservation['parcel'] }}<br>
{{ $payment->reservation['purchase_option'] === 'cash' ? 'Cash purchase' : 'Payment plan' }}</p>
<p>Down payment: {{ \App\Support\Money::format($payment->reservation['down_payment']) }}<br>
Document fee: {{ \App\Support\Money::format($payment->reservation['document_fee']) }}</p>
@else
<p>For: {{ $payment->purpose }}</p>
@endif
<p>Payment: {{ \App\Support\Money::format($payment->base_amount) }}<br>
Processing fee: {{ \App\Support\Money::format($payment->processing_fee_amount) }}<br>
<strong>Total paid: {{ \App\Support\Money::format($payment->amount) }}</strong></p>
<p>Reference: {{ $payment->uuid }}</p>
@if($payment->reservation)<p>We will follow up with you to confirm the details.</p>@endif
<p>Please keep this email for your records.</p>
</body></html>
