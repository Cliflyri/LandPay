@extends('layouts.app')
@section('title','Payment notification | LandPay')
@section('body_class','admin-page')
@section('content')
@include('portal._secure-invoice-notice')
@php
$statusLabel = match ($intent->status) {
    'received' => 'Payment received',
    'cancelled' => 'Payment notification cancelled',
    'failed' => 'Payment unsuccessful',
    'review_required' => 'Checking your payment',
    'checkout_pending' => 'Awaiting payment confirmation',
    'announced' => $intent->method === 'card' ? 'Awaiting payment confirmation' : 'Administrator notified',
    default => 'Payment status',
};
@endphp
<section class="admin-section"><div class="container site-container">
<div class="admin-heading"><div><span class="eyebrow eyebrow-dark">Client portal</span><h1>{{$statusLabel}}</h1></div></div>
@if(session('success'))<div class="alert alert-success mt-4">{{session('success')}}</div>@endif
<div class="admin-next-card mt-4">
<span class="dashboard-status {{$intent->status==='received'?'status-current':'status-due'}}">{{$statusLabel}}</span>
<h2 class="mt-3">{{\App\Support\Money::format($intent->amount)}} by {{$method['name']}}</h2>
@if($intent->processing_fee_amount>0)<p>Payment amount: <strong>{{\App\Support\Money::format($intent->base_amount)}}</strong><br>Processing Fee: <strong>{{\App\Support\Money::format($intent->processing_fee_amount)}}</strong></p>@endif
@if($intent->status==='received')
<p>Payment received&mdash;you're all set. We've posted it to your account.</p>
@elseif($intent->status==='cancelled')
<p>Payment notification cancelled. This doesn't cancel any money you already sent.</p>
@elseif($intent->method==='card' && $intent->status==='review_required')
<p>We couldn't confirm your payment. Your card may have been charged&mdash;please check your card charges before trying again.</p>
@elseif($intent->method==='card' && $intent->status==='failed')
<p>Your card payment didn't go through. Check the card details or try another card. If your bank declined the payment, contact your bank.</p>
@elseif($intent->method==='card' && in_array($intent->status, ['announced', 'checkout_pending'], true))
<p>We're waiting for payment confirmation. Please check your card charges before trying again.</p>
@elseif($intent->status==='announced')
<p>We've been notified of your planned payment. We'll post it to your account once it's received and verified.</p>
@else
<p>We can't confirm this payment's status. Please contact us before trying again.</p>
@endif
<p><strong>Plan:</strong> {{$intent->paymentPlan->plan_number}}</p>
@if($intent->client_note)<p><strong>Your note:</strong> {{$intent->client_note}}</p>@endif
<div class="d-flex flex-wrap gap-2">
<a class="btn btn-outline-brand" href="{{($secureAccess ?? false) ? route('secure-invoice.show') : route('portal.dashboard')}}">{{($secureAccess ?? false) ? 'Return to invoice' : 'Return to dashboard'}}</a>
@if($intent->status==='announced' && $intent->method!=='card')<form method="post" action="{{route(($secureAccess ?? false) ? 'secure-invoice.payment.cancel' : 'portal.make-payment.cancel',$intent)}}">@csrf @method('delete')<button class="btn btn-outline-danger" type="submit">Cancel notification</button></form>@endif
</div>
</div>
</div></section>
@endsection
