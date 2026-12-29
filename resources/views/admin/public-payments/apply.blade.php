@extends('layouts.admin')
@section('title','Apply public payment | LandPay')
@section('body_class','admin-page')
@section('content')
<section class="admin-section"><div class="container-fluid dashboard-container">
<div class="admin-heading"><h1>Apply public payment</h1><a href="{{ route('admin.public-payments.apply.create', $payment) }}">Choose another client or plan</a></div>
@if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif
<div class="admin-next-card">
<h2>{{ $plan->plan_number }} &mdash; {{ $plan->title }}</h2>
<p>Client: <strong>{{ $client->organization_name ?: trim($client->first_name.' '.$client->last_name) }}</strong> ({{ $client->email }})</p>
<p>Public payment from {{ $payment->payer_name }} ({{ $payment->payer_email }})<br>
Received {{ $payment->received_at->format('M j, Y') }} &mdash; {{ $payment->purpose }}</p>
<p><strong>Apply to plan: {{ \App\Support\Money::format($amount) }}</strong><br>
Original processing fee (recorded once, not available to apply): {{ \App\Support\Money::format($payment->processing_fee_amount) }}<br>
Total already paid: {{ \App\Support\Money::format($payment->amount) }}</p>
<form id="application-options" method="get" action="{{ route('admin.public-payments.apply.create', $payment) }}" class="mb-3">
<input type="hidden" name="plan" value="{{ $plan->id }}"><input type="hidden" name="client_id" value="{{ $client->id }}">
<label for="application-amount" class="form-label">Amount to apply</label>
<input id="application-amount" name="amount" class="form-control mb-2" type="number" min="0.01" step="0.01" max="{{ number_format($payment->remainingAmount()/100, 2, '.', '') }}" value="{{ number_format($amount/100, 2, '.', '') }}" required>
<p>Remaining unapplied: {{ \App\Support\Money::format($payment->remainingAmount()) }}. Update the preview after changing the amount.</p>
<label for="overpayment" class="form-label">Apply any extra amount to</label>
<select id="overpayment" name="overpayment_disposition" class="form-select">
<option value="principal" @selected($disposition === 'principal')>Principal (credit any amount beyond the remaining balance)</option>
<option value="next_invoice_credit" @selected($disposition === 'next_invoice_credit')>Credit toward future invoices</option>
</select><button class="btn btn-outline-brand mt-2">Update preview</button>
</form>
<h3>Allocation preview</h3>
<ul>@foreach($preview['allocations'] as $allocation)<li>{{ $allocation['label'] }}@if(isset($allocation['invoice_number'])) ({{ $allocation['invoice_number'] }})@endif: {{ \App\Support\Money::format($allocation['amount']) }}</li>@endforeach</ul>
<p>No new charge or notification will be sent. The original payment date is retained. An accepted full refund through LandPay will reverse all active allocations. Plan balances are rechecked when saving.</p>
<form method="post" action="{{ route('admin.public-payments.apply.store', $payment) }}">@csrf
<input type="hidden" name="plan" value="{{ $plan->id }}"><input type="hidden" name="client_id" value="{{ $client->id }}">
<input type="hidden" name="amount" value="{{ number_format($amount/100, 2, '.', '') }}">
<input type="hidden" name="request_key" value="{{ $requestKey }}">
<input type="hidden" name="overpayment_disposition" value="{{ $disposition }}">
<label class="d-block mb-3"><input type="checkbox" name="confirm" value="1" required> I checked the client, plan, and allocation above.</label>
<button id="confirm-application" class="btn btn-brand">Apply payment to this plan</button>
<a class="btn btn-outline-brand" href="{{ route('admin.public-payments.show', $payment) }}">Cancel</a>
</form>
</div></div></section>
@endsection

@push('scripts')
<script>
(() => {
    const options = document.getElementById('application-options');
    const confirm = document.getElementById('confirm-application');
    const changed = () => { confirm.disabled = true; confirm.textContent = 'Update preview before applying'; };
    options.addEventListener('input', changed);
    options.addEventListener('change', changed);
})();
</script>
@endpush
