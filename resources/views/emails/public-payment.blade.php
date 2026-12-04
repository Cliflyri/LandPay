<!doctype html><html lang="en"><body>
@if($audience === 'refund_req')
<h1>Refund requested</h1>
<p>{{ $payment->payer_name }}, Square accepted our request to refund your full payment of {{ \App\Support\Money::format($payment->amount) }}, including any processing fee, to your original card.</p>
<p>Your bank may take time to show the credit. We will email you when Square confirms the refund is complete.</p>
@elseif($audience === 'refund')
<h1>Payment refunded</h1>
<p>{{ $payment->payer_name }}, your full payment of {{ \App\Support\Money::format($payment->amount) }}, including the processing fee, has been refunded to your original card.</p>
<p>Your bank may take time to show the refund.</p>
@else
<h1>Payment received</h1>
<p>Thank you, {{ $payment->payer_name }}. Your payment to MohaveDeals was received.</p>
<p>Payment: {{ \App\Support\Money::format($payment->base_amount) }}<br>
Processing fee: {{ \App\Support\Money::format($payment->processing_fee_amount) }}<br>
<strong>Total paid: {{ \App\Support\Money::format($payment->amount) }}</strong></p>
@endif
<p>For: {{ $payment->purpose }}</p>
<p>Reference: {{ $payment->uuid }}<br>Square payment: {{ $payment->provider_payment_id }}</p>
@if($audience === 'admin')
<p>Payer email: {{ $payment->payer_email }}</p>
<p><a href="{{ rtrim(config('app.url'), '/').'/admin/public-payments/'.$payment->uuid }}">View payment details</a></p>
@else
<p>Please keep this email for your records.</p>
@endif
</body></html>
