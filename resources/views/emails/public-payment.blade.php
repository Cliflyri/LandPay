<!doctype html><html lang="en"><body>
<h1>Payment received</h1>
<p>Thank you, {{ $payment->payer_name }}. Your payment to MohaveDeals was received.</p>
<p>Payment: {{ \App\Support\Money::format($payment->base_amount) }}<br>
Processing fee: {{ \App\Support\Money::format($payment->processing_fee_amount) }}<br>
<strong>Total paid: {{ \App\Support\Money::format($payment->amount) }}</strong></p>
<p>For: {{ $payment->purpose }}</p>
<p>Reference: {{ $payment->uuid }}<br>Square payment: {{ $payment->provider_payment_id }}</p>
@if($audience === 'admin')
<p>Payer email: {{ $payment->payer_email }}</p>
<p><a href="{{ rtrim(config('app.url'), '/').'/admin/public-payments/'.$payment->uuid }}">View payment details</a></p>
@else
<p>Please keep this email for your records.</p>
@endif
</body></html>
