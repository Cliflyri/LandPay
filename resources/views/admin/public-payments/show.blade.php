@extends('layouts.admin')
@section('title','Public payment | LandPay')
@section('content')
<section class="admin-section"><div class="container-fluid dashboard-container"><div class="admin-heading"><h1>Public payment</h1><a href="{{route('admin.public-payments.index')}}">All public payments</a></div>
@if($errors->any())<div class="alert alert-danger">{{$errors->first()}}</div>@endif
@if(session('warning'))<div class="alert alert-warning">{{session('warning')}}</div>@endif
@if(session('success'))<div class="alert alert-success">{{session('success')}}</div>@endif
<div class="admin-next-card"><h2>{{$payment->payer_name}}</h2><p>{{$payment->payer_email}}</p><p><strong>Purpose:</strong> {{$payment->purpose}}</p>
@include('admin.public-payments.reservation-details')
<p><strong>Status:</strong> {{$payment->status === 'refund_pending' ? 'Refund accepted — processing at Square' : str($payment->status)->replace('_',' ')->title()}}</p>@if($payment->status_message)<p>{{$payment->status_message}}</p>@endif
<p>Payment: {{\App\Support\Money::format($payment->base_amount)}}<br>Processing fee: {{\App\Support\Money::format($payment->processing_fee_amount)}}<br><strong>Total: {{\App\Support\Money::format($payment->amount)}}</strong></p>
<p>Reference: {{$payment->uuid}}<br>Square payment: {{$payment->provider_payment_id ?: 'Not yet confirmed'}}<br>Environment: {{$payment->environment}}</p>
@if($payment->status!=='received')<form method="post" action="{{route('admin.public-payments.check',$payment)}}">@csrf<button class="btn btn-outline-brand">Check Square status</button></form><p class="form-text">This checks an existing payment. It never starts another charge. If Square has no payment ID here, verify the reference in Square before resolving the payment.</p>@endif
<div class="mt-4 mb-4">
@php($applications = $payment->applications()->with('payment.financialTransaction.paymentPlan', 'appliedBy', 'canceledBy')->orderBy('id')->get())
<p><strong>Applied to plans:</strong> {{ \App\Support\Money::format($payment->base_amount - $payment->remainingAmount()) }}<br>
<strong>Remaining unapplied:</strong> {{ \App\Support\Money::format($payment->remainingAmount()) }} (excluding processing fee)</p>
@foreach($applications as $application)
    @php($linkedPlan = $application->payment->financialTransaction->paymentPlan)
    <div class="border-top py-3">
    <h3>{{ $application->amount > 0 ? 'Applied to plan' : 'Original processing fee retained' }}</h3>
    <p><a href="{{ route('admin.plans.show', $linkedPlan) }}">{{ $linkedPlan->plan_number }} &mdash; {{ $linkedPlan->title }}</a><br>
    {{ \App\Support\Money::format($application->amount) }} applied; {{ \App\Support\Money::format($application->processing_fee_amount) }} processing fee recorded.<br>
    {{ $application->applied_at->format('M j, Y g:i A') }} by {{ $application->appliedBy?->name ?? 'Former administrator' }}.
    <a href="{{ route('admin.payments.show', $application->payment) }}">View plan payment</a></p>
    @if($application->canceled_at)
        <p><strong>Canceled</strong> {{ $application->canceled_at->format('M j, Y g:i A') }} by {{ $application->canceledBy?->name ?? 'Former administrator' }}: {{ $application->cancellation_reason }}</p>
    @elseif($application->amount > 0 && $payment->status === 'received' && !$payment->actions->contains(fn ($action) => $action->type === 'refund' && $action->status !== 'failed'))
        <details><summary>Cancel allocation</summary>
        <p>This only reverses this allocation and restores unapplied funds. It does not refund the card or change other allocations.</p>
        <form method="post" action="{{ route('admin.public-payments.applications.cancel', [$payment, $application]) }}">@csrf
            <label class="form-label" for="cancel-reason-{{ $application->id }}">Reason</label>
            <input id="cancel-reason-{{ $application->id }}" name="reason" class="form-control" maxlength="500" required>
            <label class="d-block my-2"><input type="checkbox" name="confirm" value="1" required> Cancel this allocation only.</label>
            <button class="btn btn-outline-danger">Cancel allocation</button>
        </form></details>
    @endif
    </div>
@endforeach
@if($payment->plan_reversal_error)<div class="alert alert-warning">{{ $payment->plan_reversal_error }}</div>@endif
@if($applications->isNotEmpty())
    <div class="border-top pt-2 mt-3 small">
        <strong>Dashboard notices</strong>
        @forelse($paymentNotices as $notice)
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mt-2">
            <span>{{ $notice->title }}</span>
            <form method="post" action="{{ route('admin.notices.dismiss', $notice) }}">@csrf
                <button class="btn btn-sm btn-outline-brand">Dismiss notice</button>
            </form>
        </div>
        @empty
        <p class="text-muted mb-0 mt-1">No active dashboard notices for this payment.</p>
        @endforelse
    </div>
@endif
@if($payment->remainingAmount() > 0 && $payment->status === 'received' && $payment->received_at && !$payment->actions->contains(fn ($action) => $action->type === 'refund' && $action->status !== 'failed'))
    <a class="btn btn-outline-brand" href="{{ route('admin.public-payments.apply.create', $payment) }}">{{ $applications->isEmpty() ? 'Apply to client plan' : 'Apply remaining funds' }}</a>
    <p class="form-text">You can create the client and plan first, then return here to apply this payment.</p>
@endif
</div>
@include('admin.public-payments.actions')
<h3 class="mt-4">Email delivery</h3>
@forelse($payment->emails as $email)<p>{{$email->audience === 'refund_req' ? 'Refund request' : $email->audience}}: {{$email->recipient}} &mdash; {{$email->status}}</p>
@if(in_array($email->status,['pending','failed'],true))<form method="post" action="{{route('admin.public-payments.retry',[$payment,$email])}}">@csrf<button class="btn btn-sm btn-outline-brand">Retry email</button></form>@endif
@if($email->status==='sending')<p class="form-text">Delivery is in progress or its result is uncertain. Verify delivery before resending.</p>@endif
@empty<p>Emails are created once payment is confirmed.</p>@endforelse
</div></div></section>
@endsection
