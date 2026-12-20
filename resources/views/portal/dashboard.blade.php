@extends('layouts.app')
@section('title','My account | LandPay')
@section('body_class','admin-page')
@section('content')
<section class="admin-section client-dashboard-section"><div class="container site-container"><div class="admin-heading d-flex justify-content-between align-items-end gap-3"><div><span class="eyebrow eyebrow-dark">Client portal</span><h1>Hello, {{$account->displayName()}}</h1><p>Your current payment status and recent account activity.</p></div><div><a class="btn btn-outline-brand" href="{{route('portal.messages.index')}}">Messages &amp; documents</a> <a class="btn btn-outline-brand" href="{{route('portal.account.show')}}">Account</a> @if(session('portal_impersonation'))<form class="d-inline" method="post" action="{{route('admin.portal-access.destroy')}}">@csrf @method('DELETE')<button class="btn btn-outline-brand">Return to administration</button></form>@else<form class="d-inline" method="post" action="{{route('portal.logout')}}">@csrf<button class="btn btn-outline-brand">Sign out</button></form>@endif</div></div>

@include('portal.account._contact-notice')

@if($unreadMessageThreads->isNotEmpty())

<div class="alert alert-warning  portal-message-alert mt-4" role="status">
    <div class="d-flex flex-wrap justify-content-between align-items-start gap-3">
        <div>
            <strong>{{ $unreadMessageThreads->count() === 1 ? 'New secure message' : 'Unread secure messages' }}</strong>
            @foreach($unreadMessageThreads as $messageThread)
                <div><a href="{{ route('portal.messages.show',$messageThread) }}">{{ $messageThread->subject }}</a></div>
            @endforeach
        </div>
        <a class="btn btn-sm btn-outline-brand" href="{{ route('portal.messages.index') }}">View all messages</a>
    </div>
</div>
@endif

@include('closing.client')
@php
$propertyProgressPlans = $planSummaries->filter(fn ($summary) => $summary['plan']->closing?->compactProgress());
$propertyProgressFirst = $amountDue <= 0 && !$planSummaries->contains(fn ($summary) => app(\App\Services\FinancialBalanceService::class)->contractBalance($summary['plan']) > 0);
@endphp
@if($propertyProgressFirst)
@include('closing.property-progress')
@endif


<div class="row g-4 mt-2">
    <div class="col-12">
        <article class="admin-summary-card">
            <div class="row g-3">
                <h2>Your Monthly Payments</h2>
                <div class="col-sm-6">
                    <span>Amount due</span>
                    <strong class="{{ $amountDue > 0 ? 'balance-due' : '' }}">{{ \App\Support\Money::format($amountDue) }}</strong>
                    @if($openInvoiceRows->count() === 1)
                        @include('portal._invoice-description', ['descriptionInvoice' => $openInvoiceRows->first()['invoice']])
                    @endif
                </div>
                <div class="col-sm-6 border-sm-start">
                    <span>Account credit</span>
                    <strong>{{ \App\Support\Money::format($accountCredit) }}</strong>
                    <small>{{ $accountCredit > 0 ? 'Available to apply to invoices.' : 'No available credit.' }}</small>
                </div>
            </div>

            <span class="dashboard-status {{ $status['class'] }}" style="white-space: normal; line-height: 1.5;">
                {{ $status['label'] }}
    @if($amountDue <= 0 && $payments->isNotEmpty())
        @php($lastPayment = $payments->first())
        &mdash; Thank you for your last payment of {{ \App\Support\Money::format($lastPayment->gross_amount) }} on <a href="{{ route('portal.payments.show', $lastPayment) }}">{{ $lastPayment->received_date->format('M j, Y') }}</a>.
    @endif               
            </span>

            @if ($openInvoiceRows->count() > 1)
                <div class="mt-3">
                    <div class="fw-semibold mb-1">Open invoices</div>

                    @foreach ($openInvoiceRows as $row)
                        <div class="d-flex justify-content-between gap-3 small">
                            <div>
                                <a href="{{ route('portal.invoices.show', $row['invoice']) }}">{{ $row['invoice']->invoice_number }}</a>
                                @include('portal._invoice-description', ['descriptionInvoice' => $row['invoice']])
                            </div>

                            <span class="fw-normal">
                                Dated {{ $row['invoice']->issue_date->format('M j, Y') }}
                                &middot;
                                Late after {{ $row['invoice']->due_date->format('M j, Y') }}
                            </span>

                            <span>
                                {{ \App\Support\Money::format($row['balance']) }}
                            </span>
                        </div>
                    @endforeach

                    <hr class="my-2">

                    <div class="d-flex justify-content-between gap-3 fw-semibold">
                        <span>Total</span>
                        <span>{{ \App\Support\Money::format($amountDue) }}</span>
                    </div>
                </div>
            @endif

            @if ($openInvoiceRows->count() === 1)
                <a
                    class="btn btn-brand mt-3"
                    href="{{ route('portal.invoices.show', $openInvoiceRows->first()['invoice']) }}"
                >
                    View invoice
                </a>
            @elseif ($openInvoiceRows->count() > 1)
                <a
                    class="btn btn-brand mt-3"
                    href="{{ route('portal.invoices.index') }}"
                >
                    View all invoices
                </a>
            @endif

            @if (\App\Models\AppSetting::valueFor('client_payments_enabled', '0') === '1')
                <a
                    class="btn btn-sun mt-3"
                    href="{{ route('portal.make-payment.create') }}"
                >
                    Make a payment
                </a>
            @endif
        </article>
    </div>
</div>

@if(!$propertyProgressFirst)
@include('closing.property-progress')
@endif

@if($pendingPaymentIntents->isNotEmpty())<div class="admin-next-card mt-4"><h2>Payment notices awaiting admin confirmation</h2>@foreach($pendingPaymentIntents as $pending)<p class="mb-2">
<a href="{{ route('portal.make-payment.show', $pending) }}">
    {{ \App\Support\Money::format($pending->amount) }}
    by {{ str($pending->method)->replace('_', ' ')->title() }}
    for plan {{ $pending->paymentPlan->plan_number }}
</a>&nbsp;&nbsp;
    <span class="dashboard-status status-due">{{str($pending->status)->replace('_',' ')->title()}}</span></p>@endforeach</div>@endif
@if($planSummaries->isNotEmpty())<div class="admin-next-card mt-4"><h2>{{$planSummaries->count()>1?'Your Plans':'Your Plan'}}</h2>@foreach($planSummaries as $summary)<div class="mb-3"><strong>{{$summary['plan']->plan_number}}</strong> &middot; {{$summary['plan']->title}}
<p class="mb-1">Your payment plan payments are <strong>{{\App\Support\Money::format($summary['monthly_payment'])}} per month</strong>.</p>
@if($summary['next_invoice'])
<div class="dashboard-status status-current d-block mt-2" style="white-space: normal; line-height: 1.5; font-size: .85rem; font-weight: 600;">
@if($summary['next_invoice']['credit'] > 0)
Next invoice: {{ $summary['next_invoice']['date']->format('M j, Y') }} &middot; {{ \App\Support\Money::format($summary['next_invoice']['amount']) }} &middot; Estimated amount due after credit: {{ \App\Support\Money::format($summary['next_invoice']['due']) }}
@else
Your next invoice is expected on {{ $summary['next_invoice']['date']->format('M j, Y') }} for {{ \App\Support\Money::format($summary['next_invoice']['amount']) }}.
@endif
</div>
@endif
</div>@endforeach<small class="text-muted d-block mt-3">Larger payments may be sent at any time and 100% of the extra goes toward principal balance or next invoice. Additional payments can be made at any time; there are no pre-payment penalties.</small></div>@endif
@foreach($planSummaries as $summary)
@include('property.card',['propertyPlan'=>$summary['plan'],'admin'=>false])
@endforeach
@if($showImprovementsCard)
@include('improvements.card',['admin'=>false])
@endif
<div class="row g-4 mt-2"><div class="col-lg-7"><div class="admin-next-card"><div class="d-flex justify-content-between"><div><h2>Recent invoices</h2><small class="text-muted">Payment is due upon receipt.</small></div><a href="{{route('portal.invoices.index')}}">View all</a></div><table class="table"><thead><tr><th>Invoice</th><th>Late after</th><th class="text-end">Balance</th></tr></thead><tbody>@forelse($invoices as $row)<tr><td><a href="{{route('portal.invoices.show',$row['invoice'])}}">{{$row['invoice']->invoice_number}}</a></td><td>{{$row['invoice']->due_date->format('M j, Y')}}</td><td class="money-cell">{{\App\Support\Money::format($row['balance'])}}</td></tr>@empty<tr><td colspan="3">No invoices yet.</td></tr>@endforelse</tbody></table></div></div>
<div class="col-lg-5"><div class="admin-next-card"><div class="d-flex justify-content-between"><h2>Recent payments</h2><a href="{{route('portal.payments.index')}}">View all</a></div><table class="table"><thead><tr><th>Date</th><th class="text-end">Amount</th></tr></thead><tbody>@forelse($payments as $payment)<tr><td><a href="{{route('portal.payments.show',$payment)}}">{{$payment->received_date->format('M j, Y')}}</a></td><td class="money-cell">{{\App\Support\Money::format($payment->gross_amount)}}</td></tr>@empty<tr><td colspan="2">No payments yet.</td></tr>@endforelse</tbody></table></div></div></div></div></section>
@endsection
