@extends('layouts.admin')
@section('title',$plan->title.' | LandPay')
@section('body_class','admin-page')
@section('content')
@php
$canClosePlan = app(\App\Services\ClosingWorkflowService::class)->canClosePlan($plan, $contractBalance, $openInvoiceBalance);
$primaryMembership = $plan->memberships->firstWhere('role', 'primary');
$primaryClient = $primaryMembership?->client;
$primaryClientName = $primaryClient?->organization_name ?: trim(($primaryClient?->first_name ?? '').' '.($primaryClient?->last_name ?? ''));
$nextPayableInvoice=$plan->invoices->filter(fn($candidate)=>in_array($plan->status,['active','paused'],true)&&in_array($candidate->status,[\App\Enums\InvoiceStatus::Issued,\App\Enums\InvoiceStatus::PartiallyPaid],true)&&app(\App\Services\FinancialBalanceService::class)->invoiceBalance($candidate)>0)->sortBy(fn($candidate)=>[$candidate->due_date->timestamp,$candidate->issue_date->timestamp,$candidate->id])->first();
@endphp
<section class="admin-section"><div class="container-fluid dashboard-container px-2">
<div class="admin-heading d-flex flex-wrap justify-content-between align-items-end gap-3">
    <div>
        <span class="eyebrow eyebrow-dark">Payment plan</span>
        
<h1 class="d-flex flex-wrap align-items-center gap-2">
    {{ $plan->plan_number }} @include('admin.plans.partials.repayment-status', ['repaymentPlan' => $plan])   &middot;
    @if($primaryClient)
        <a class="dashboard-client-link" style="font-size: 60%;" href="{{ route('admin.clients.show',$primaryClient) }}">
            {{ $primaryClientName }}
        </a>
    @else
    @if($plan->status === 'draft')
    <span class="dashboard-status status-due ms-2"
          style="font-size:1rem; letter-spacing:.05em; padding:.5rem 1rem; border:2px solid currentColor;"
          title="This plan has not been activated">
        DRAFT - NOT ACTIVE
    </span>
    @endif
        No primary client
    @endif

    @if($plan->accelerated_testing_mode)
    <a
    href="{{ route('admin.plans.edit', $plan) }}#accelerated_testing_mode"
    class="text-decoration-none"
    title="Testing mode enabled — click to edit"
    >
    <span
        class="dashboard-status status-due ms-2"
        style="font-size:1rem; letter-spacing:normal; padding:.35rem .8rem;"
        title="Accelerated testing mode (daily billing cycle)"
    >
        TEST: Daily Billing
    </span>
    </a>
    @endif
@include('admin.plans.partials.termination-badge')
</h1>
@if($plan->status === 'terminated')
<div class="alert alert-secondary mt-3"><strong>Servicing ended &mdash; historical balances excluded from receivables.</strong><div style="white-space:pre-wrap">{{ $plan->termination_reason ?: 'No termination reason recorded.' }}</div></div>
@elseif($plan->status === 'closed' && filled($plan->closure_notes))
<div class="alert alert-secondary mt-3"><strong>Plan closed</strong><div style="white-space:pre-wrap">{{ $plan->closure_notes }}</div></div>
@endif
        <p class="mb-0">APN / Plan # {{ $plan->plan_number }} <span aria-hidden="true">&middot;</span> {{ $plan->status === 'paused' && $plan->paused_on_hold ? 'On hold' : ucfirst($plan->status) }} <span aria-hidden="true">&middot;</span> {{ $plan->title }} @if(filled($plan->property_county))<span class="text-muted"> · County: {{$plan->property_county}}</span>@endif</p>

    </div>
    <div class="d-flex flex-wrap gap-2">
        @if($primaryClient)<a class="btn btn-outline-brand" href="{{ route('admin.messages.create',['client'=>$primaryClient->id,'plan'=>$plan->id]) }}">Secure message</a>@endif
        @if($plan->status === 'draft')
        <form method="post" action="{{route('admin.contract-setups.activate',$plan)}}" onsubmit="return confirm('Activate this plan? The down/first payment invoice may be created and emailed immediately. Recurring invoicing begins on the configured first recurring invoice date.');">@csrf
            @if($plan->first_scheduled_invoice_date?->lt(today()))
                <div class="alert alert-warning py-2 mb-2"><strong>The first recurring invoice date has passed.</strong> Activation will skip missed recurring invoices; create any catch-up invoice manually.
                    <div class="form-check mt-1"><input class="form-check-input" type="checkbox" name="acknowledge_skipped_recurring_invoice" value="1" id="acknowledge-skipped-recurring" required><label class="form-check-label" for="acknowledge-skipped-recurring">I understand and want to activate without creating missed invoices.</label></div>
                </div>
            @endif
            <button class="btn btn-brand">Activate plan</button>
        </form>
        <form method="post" action="{{route('admin.contract-setups.delete-draft',$plan)}}" onsubmit="return confirm('Permanently delete this draft plan and its temporary contracts? Client records will be kept.');">@csrf @method('DELETE')<button class="btn btn-outline-danger">Delete draft</button></form>
        @else
        <a class="btn btn-outline-brand" href="{{ route('admin.plans.invoices.create',$plan) }}">Review/Issue next invoice</a>
        <a class="btn btn-outline-brand" href="{{ route('admin.plans.invoices.manual.create',$plan) }}">Create invoice</a>
        <a class="btn btn-brand" href="{{ route('admin.plans.payments.create',$plan) }}">Record payment</a>
        @if($nextPayableInvoice)<button class="btn btn-brand" type="button" data-bs-toggle="modal" data-bs-target="#pay-invoice-full-{{$nextPayableInvoice->id}}-plan">Pay invoice in full</button>@endif
        @endif
        <button class="btn btn-outline-brand" type="button" data-bs-toggle="modal" data-bs-target="#sale-completion-{{ $plan->id }}">Adjust completion date</button>
        <a class="btn btn-brand" href="{{ route('admin.plans.edit',$plan) }}">Edit plan</a>
        <a class="btn btn-outline-brand" href="{{ route('admin.dashboard') }}">Back to dashboard</a>
    </div>
</div>

@if($canClosePlan)
<div class="plan-close-callout d-flex flex-wrap align-items-center justify-content-between gap-3">
    <div><strong class="d-block mb-1">Plan closing completed</strong><span>Recording confirmed and balances settled.</span></div>
    <button class="btn btn-sm btn-plan-close" type="button" data-bs-toggle="modal" data-bs-target="#close-plan-{{ $plan->id }}">Mark plan closed</button>
</div>
@include('admin.plans.partials.close-modal', ['closePlan' => $plan])
@elseif(in_array($plan->status, ['active', 'paused'], true) && $plan->closing?->status === 'completed' && $plan->closing?->recorded_on)
<div class="alert alert-warning py-2">
    Recording confirmed. Settle the outstanding balances before closing this plan:
    @if($contractBalance > 0)<a href="#plan-balances">Contract {{ \App\Support\Money::format($contractBalance) }}</a>@endif
    @foreach($plan->invoices as $closingInvoice)
        @php
            $closingInvoiceBalance = app(\App\Services\FinancialBalanceService::class)->invoiceBalance($closingInvoice);
        @endphp
        @if($closingInvoiceBalance > 0)
        <a class="ms-2" href="{{ route('admin.invoices.show', $closingInvoice) }}">{{ $closingInvoice->invoice_number }}: {{ \App\Support\Money::format($closingInvoiceBalance) }}</a>
        @endif
    @endforeach
</div>
@endif

@php
    $remindersGloballyEnabled = \App\Models\AppSetting::valueFor('reminders_automated_enabled', '0') === '1';
@endphp
<div class="d-flex flex-wrap align-items-center gap-2 mt-3">
    <strong class="me-1">Email automation:</strong>
    @if($plan->status === 'paused')
        <span class="badge text-bg-warning">Scheduled invoices: Paused</span>
    @else
        <span class="badge {{ $plan->scheduled_invoice_email_enabled ? 'text-bg-success' : 'text-bg-secondary' }}">Scheduled invoices: {{ $plan->scheduled_invoice_email_enabled ? 'On' : 'Off' }}</span>
    @endif
    @if($plan->status === 'paused')
        <span class="badge text-bg-warning">Payment reminders: Paused</span>
    @elseif($plan->automated_reminders_enabled && ! $remindersGloballyEnabled)
        <span class="badge text-bg-warning">Payment reminders: Disabled globally</span>
    @else
        <span class="badge {{ $plan->automated_reminders_enabled ? 'text-bg-success' : 'text-bg-secondary' }}">Payment reminders: {{ $plan->automated_reminders_enabled ? 'On' : 'Off' }}</span>
    @endif
    <span class="badge {{ $plan->automatic_invoice_email_enabled ? 'text-bg-success' : 'text-bg-secondary' }}">Manual invoices: {{ $plan->automatic_invoice_email_enabled ? 'On' : 'Off' }}</span>
    <a class="small" href="{{ route('admin.plans.edit',$plan) }}#email-automation">Edit settings</a>
</div>

@if(session('success'))<div class="alert alert-success mt-4">{{session('success')}}</div>@endif
@if($errors->any())<div class="alert alert-danger mt-3" role="alert"><ul class="mb-0">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
@include('closing.admin')
<ul class="nav nav-tabs mt-4">
    <li class="nav-item"><a class="nav-link {{ ! in_array(request('tab'), ['ledger', 'communications']) ? 'active' : '' }}" href="{{ route('admin.plans.show', $plan) }}">Plan overview</a></li>
    <li class="nav-item"><a class="nav-link {{ request('tab') === 'ledger' ? 'active' : '' }}" href="{{ route('admin.plans.show', ['plan' => $plan, 'tab' => 'ledger']) }}">Account ledger</a></li>
    <li class="nav-item"><a class="nav-link {{ request('tab') === 'communications' ? 'active' : '' }}" href="{{ route('admin.plans.show', ['plan' => $plan, 'tab' => 'communications']) }}">Communication log</a></li>
</ul>

@if(request('tab') === 'communications')
@include('admin.plans.partials.communication-log')
@elseif(request('tab') === 'ledger')
<div class="admin-next-card mt-4">
    <div class="d-flex flex-wrap justify-content-between align-items-start gap-3">
        <div><h2 class="mb-1">Account ledger</h2><p class="text-muted mb-0">Payment reconciliation for plan # {{ $plan->plan_number }}.</p></div>
        <div class="text-end">
            <span class="text-muted d-block">Original contract amount</span>
            <strong class="fs-5 d-block">{{ \App\Support\Money::format($plan->original_purchase_balance) }}</strong>
            <span class="d-block small mt-2 text-nowrap">
                Purchase price: <strong>{{ \App\Support\Money::format($plan->purchase_price) }}</strong>
                + Doc Fee: <strong>{{ \App\Support\Money::format($plan->documentation_fee_standard - $plan->documentation_fee_waived) }}</strong>
                - Previously paid in: <strong>{{ \App\Support\Money::format($previousPaid) }}</strong>
            </span>
            <span class="d-block">Opening ledger balance: <strong>{{ \App\Support\Money::format($plan->original_purchase_balance - $previousPaid) }}</strong></span>
        </div>
    </div>
    <div class="row g-3 mt-2">
        <div class="col-6 col-lg"><span class="text-muted d-block small">Payments received</span><strong>{{ \App\Support\Money::format($ledgerPayments) }}</strong></div>
        <div class="col-6 col-lg"><span class="text-muted d-block small">Fees paid</span><strong>{{ \App\Support\Money::format($ledgerFees) }}</strong></div>
        <div class="col-6 col-lg"><span class="text-muted d-block small">Applied to contract</span><strong>{{ \App\Support\Money::format($ledgerPrincipal) }}</strong></div>
        <div class="col-6 col-lg"><span class="text-muted d-block small">Principal paid</span><strong>{{ \App\Support\Money::format($principalPaid) }}</strong></div>
        <div class="col-6 col-lg"><span class="text-muted d-block small">Contract balance</span><strong>{{ \App\Support\Money::format($contractBalance) }}</strong></div>
        <div class="col-6 col-lg"><span class="text-muted d-block small">Current payoff</span><strong>{{ \App\Support\Money::format($currentPayoff) }}</strong></div>
        <div class="col-6 col-lg"><span class="text-muted d-block small">Unused credit</span><strong>{{ \App\Support\Money::format($clientCredit) }}</strong>@if($clientCredit > 0 && $creditTransferPlans->isNotEmpty()) <button type="button" class="btn btn-link btn-sm p-0 ms-2" data-bs-toggle="modal" data-bs-target="#transfer-credit">Transfer</button>@endif</div>
    </div>
    <div class="table-responsive mt-4">
        <table class="table table-sm table-striped align-middle mb-0">
            @php
                $oldestFirst = request('ledger_order') === 'asc';
            @endphp
            <thead><tr><th aria-sort="{{ $oldestFirst ? 'ascending' : 'descending' }}"><a href="{{ route('admin.plans.show', ['plan' => $plan, 'tab' => 'ledger', 'ledger_order' => $oldestFirst ? 'desc' : 'asc']) }}" title="{{ $oldestFirst ? 'Show newest first' : 'Show oldest first' }}">Date / activity <span aria-hidden="true">@if($oldestFirst)&uarr;@else&darr;@endif</span></a></th><th>Invoice</th><th class="text-end">Payment</th><th class="text-end">Fee</th><th class="text-end">Applied to contract</th><th class="text-end">Credit change</th><th class="text-end">Contract balance</th></tr></thead>
            <tbody>
            @forelse($oldestFirst ? $ledgerRows : $ledgerRows->reverse() as $row)
                <tr class="{{ $row['reversal'] ? 'text-muted' : '' }}">
                    <td class="text-nowrap">@if($row['payment'])<a class="dashboard-plan-link" href="{{ route('admin.payments.show', $row['payment']) }}">{{ $row['date']->format('M j, Y') }}</a>@else{{ $row['date']->format('M j, Y') }}@endif<span class="d-block text-muted small">{{ $row['description'] }}</span>@if($row['reversal'])<span class="badge text-bg-light">Reversal</span>@endif</td>
                    <td>@foreach($row['invoices'] as $invoice)<a class="dashboard-plan-link" href="{{ route('admin.invoices.show', $invoice) }}">{{ $invoice->invoice_number }}</a>{{ !$loop->last ? ', ' : '' }}@endforeach</td>
                    <td class="money-cell">{{ $row['amount'] !== 0 ? \App\Support\Money::format($row['amount']) : '—' }}</td>
                    <td class="money-cell">{{ $row['fee'] !== 0 ? \App\Support\Money::format($row['fee']) : '—' }}</td>
                    <td class="money-cell">{{ $row['principal'] !== 0 ? \App\Support\Money::format($row['principal']) : '—' }}</td>
                    <td class="money-cell">{{ $row['credit'] !== 0 ? ($row['credit'] > 0 ? '+' : '-').\App\Support\Money::format(abs($row['credit'])) : '—' }}</td>
                    <td class="money-cell"><strong>{{ \App\Support\Money::format($row['balance']) }}</strong></td>
                </tr>
            @empty
                <tr><td colspan="7" class="dashboard-empty"><strong>No account activity yet</strong><span>Payments and balance-changing activity will appear here when posted.</span></td></tr>
            @endforelse
            </tbody>
            <tfoot class="table-group-divider">
                <tr class="fw-bold">
                    <th colspan="2">Totals / ending balance</th>
                    <th class="money-cell">{{ \App\Support\Money::format($ledgerPayments) }}</th>
                    <th class="money-cell">{{ \App\Support\Money::format($ledgerFees) }}</th>
                    <th class="money-cell">{{ \App\Support\Money::format($ledgerPrincipal) }}</th>
                    <th class="money-cell">{{ ($ledgerCredit > 0 ? '+' : ($ledgerCredit < 0 ? '-' : '')).\App\Support\Money::format(abs($ledgerCredit)) }}</th>
                    <th class="money-cell">{{ \App\Support\Money::format($ledgerRows->last()['balance'] ?? $contractBalance) }}</th>
                </tr>
            </tfoot>
        </table>
    </div>
</div>
@else<div class="row g-4 mt-3">
    <div class="col-md-3"><article class="admin-summary-card" id="plan-balances"><span>Contract balance</span><strong>{{\App\Support\Money::format($contractBalance)}}</strong><span class="d-block text-muted fs-6">{{ $contractBalance <= 0 ? 'Paid off' : '('.\App\Support\Money::format($currentPayoff).' payoff)' }}</span></article></div>
    <div class="col-md-3"><article class="admin-summary-card">
        <span>Current Due</span>
        <strong class="{{ $openInvoiceBalance > 0 ? 'balance-due' : '' }}">{{ \App\Support\Money::format($openInvoiceBalance) }}</strong>
        @php
            $lastPayment = $payments->first(fn ($payment) => $payment->financialTransaction?->reversedBy === null);
        @endphp

        <span class="d-block mt-3">Account credit</span><strong>{{\App\Support\Money::format($clientCredit)}}</strong>@if($clientCredit > 0 && $creditTransferPlans->isNotEmpty()) <button type="button" class="btn btn-link btn-sm p-0 ms-2" data-bs-toggle="modal" data-bs-target="#transfer-credit">Transfer</button>@endif @if($clientCredit > 0 && $openInvoiceBalance > 0)<div class="mt-2"><button class="btn btn-sm btn-outline-brand" type="button" data-bs-toggle="modal" data-bs-target="#apply-account-credit">Apply to open invoices</button></div>@endif</article></div>
    <div class="col-md-3"><article class="admin-summary-card"><span>Total applied to contract</span><strong>{{\App\Support\Money::format($paidInValue)}}</strong><span class="d-block text-muted fs-6">Principal paid: <strong>{{\App\Support\Money::format($principalPaid)}}</strong></span></article></div>
    <div class="col-md-3"><article class="admin-summary-card"><span>Monthly payment</span>
    
<span class="d-block text-muted fs-6">
          {{\App\Support\Money::format($plan->customary_monthly_payment)}}  + {{ \App\Support\Money::format($plan->monthly_service_fee) }} fee
        </span>

        <span class="d-block text-muted fs-6">
            Total monthly:
            <strong>{{ \App\Support\Money::format($plan->customary_monthly_payment + $plan->monthly_service_fee) }}</strong>
        </span>
    </article></div>
</div>

<div class="admin-next-card mt-4" id="pause-plan-controls">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
        <h2 class="mb-0">Plan details</h2>
        @if(in_array($plan->status, ['active','paused'], true))
        <button class="btn btn-sm {{ $plan->status === 'paused' ? 'btn-warning' : 'btn-outline-danger' }}" type="button" data-bs-toggle="collapse" data-bs-target="#billingScheduleControl" aria-expanded="{{ $plan->status === 'paused' ? 'true' : 'false' }}" aria-controls="billingScheduleControl">{{ $plan->status === 'paused' ? ($plan->paused_on_hold ? 'On hold — resume plan' : 'Paused — resume plan') : 'Pause plan' }}</button>
        @endif
    </div>
    @if(in_array($plan->status, ['active','paused'], true))
    <div class="collapse {{ $plan->status === 'paused' ? 'show' : '' }}" id="billingScheduleControl">
        <div class="border rounded bg-light p-3 mt-3">
        @if($plan->status === 'paused')
            @php
                $plannedResumeDate = $plan->currentPause?->planned_resume_date;
            @endphp
            <p class="small mb-2"><strong>@if($plannedResumeDate)Billing schedule paused. Auto resume scheduled for {{ $plannedResumeDate->format('F j, Y') }}.@else Billing schedule paused until manually resumed.@endif</strong> Scheduled invoices and automated reminders are suspended. Payments remain available.</p>
            <form method="post" action="{{ route('admin.plans.pause-label',$plan) }}" class="d-flex align-items-center gap-2 mb-3">@csrf
                <label class="small mb-0" for="pause-label">Label</label>
                <select class="form-select form-select-sm w-auto" id="pause-label" name="pause_label"><option value="paused" @selected(!$plan->paused_on_hold)>Paused</option><option value="on_hold" @selected($plan->paused_on_hold)>On hold</option></select>
                <button class="btn btn-outline-secondary btn-sm">Save label</button>
                @if($plan->paused_on_hold)<span class="badge" style="background:#e5d8c4;color:#514536">On hold</span>@endif
            </form>
            <form method="post" action="{{ route('admin.plans.planned-resume',$plan) }}" class="row g-2 align-items-end mb-3">
                @csrf
                <div class="col-md-4">
                    <label class="form-label small" for="planned-resume-date">Automatically resume on (optional)</label>
                    <input class="form-control form-control-sm" id="planned-resume-date" type="date" name="planned_resume_date" min="{{ today()->toDateString() }}" value="{{ old('planned_resume_date', $plannedResumeDate?->toDateString()) }}" aria-describedby="planned-resume-help">
                    @error('planned_resume_date')<div class="text-danger small">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-auto"><button class="btn btn-outline-secondary btn-sm">Save resume date</button></div>
                <div class="col-12 small">
                    @if(!$plannedResumeDate)<p class="mb-1">Paused until manually resumed.</p>@endif
                    <p class="text-muted mb-0" id="planned-resume-help">Resumes during the daily billing run (6:00 AM, application time), using the normal monthly invoice schedule. Choosing today resumes on the next run. Clear the date and save to cancel automatic resume.</p>
                </div>
            </form>
            <form method="post" action="{{ route('admin.plans.resume',$plan) }}" class="row g-2 align-items-end">@csrf
                <div class="col-md-3"><label class="form-label small">Resume effective</label><input class="form-control form-control-sm" type="date" name="resume_date" value="{{ today()->format('Y-m-d') }}" required></div>
                <div class="col-md-6"><label class="form-label small">Resume note</label><input class="form-control form-control-sm" name="resume_note" maxlength="500"></div>
                <div class="col-md-3"><button class="btn btn-brand btn-sm w-100">Resume plan</button></div>
            </form>
        @else
            <p class="small text-muted mb-2">Stops scheduled invoices and automated reminders. Payments remain available; paused periods are not back-billed. Leave the resume date blank to pause until manually resumed. Otherwise, resumes during the daily billing run (6:00 AM, application time), using the normal monthly invoice schedule.</p>
            <form method="post" action="{{ route('admin.plans.pause',$plan) }}" class="row g-2 align-items-end">@csrf
                <div class="col-md-3"><label class="form-label small">Pause effective</label><input class="form-control form-control-sm" type="date" name="pause_date" value="{{ today()->format('Y-m-d') }}" required></div>
                <div class="col-md-3"><label class="form-label small">Automatically resume on (optional)</label><input class="form-control form-control-sm" type="date" name="planned_resume_date" min="{{ today()->toDateString() }}"></div>
                <div class="col-md-2"><label class="form-label small">Label</label><select class="form-select form-select-sm" name="pause_label"><option value="paused">Paused</option><option value="on_hold">On hold</option></select></div>
                <div class="col-md-2"><label class="form-label small">Reason</label><input class="form-control form-control-sm" name="reason" maxlength="500" required></div>
                <div class="col-md-2"><button class="btn btn-outline-danger btn-sm w-100">Pause plan</button></div>
            </form>
        @endif
        </div>
    </div>
    @endif
    <dl class="row mb-0 mt-3">
        <dt class="col-sm-4 col-lg-3">Next scheduled invoice</dt><dd class="col-sm-8 col-lg-9">{{ $nextInvoiceDate?->format('F j, Y') ?? ($plan->status === 'paused' ? ($plan->paused_on_hold ? 'On hold' : 'Paused') : 'Not scheduled') }}</dd>
        <dt class="col-sm-4 col-lg-3">Purchase price</dt><dd class="col-sm-8 col-lg-9">{{\App\Support\Money::format($plan->purchase_price)}}</dd>
        <dt class="col-sm-4 col-lg-3">Down/First payment</dt><dd class="col-sm-8 col-lg-9">{{\App\Support\Money::format((int) $plan->first_payment_amount)}}</dd>
        <dt class="col-sm-4 col-lg-3">Documentation fee</dt><dd class="col-sm-8 col-lg-9">{{\App\Support\Money::format($plan->documentation_fee_standard)}}</dd>
        <dt class="col-sm-4 col-lg-3">Documentation fee waived</dt><dd class="col-sm-8 col-lg-9">{{\App\Support\Money::format($plan->documentation_fee_waived)}}@if($plan->documentation_fee_waived > 0) &mdash; {{ $plan->documentation_fee_waiver_reason }}@endif</dd>
        <dt class="col-sm-4 col-lg-3">Documentation fee charged</dt><dd class="col-sm-8 col-lg-9">{{\App\Support\Money::format($plan->documentation_fee_standard - $plan->documentation_fee_waived)}}</dd>
        <dt class="col-sm-4 col-lg-3">Total first payment</dt><dd class="col-sm-8 col-lg-9">{{\App\Support\Money::format((int) $plan->first_payment_amount + $plan->documentation_fee_standard - $plan->documentation_fee_waived)}}</dd>
        <dt class="col-sm-4 col-lg-3">Amount previously paid in</dt><dd class="col-sm-8 col-lg-9">{{\App\Support\Money::format($previousPaid)}}</dd>
        <dt class="col-sm-4 col-lg-3">Adjusted initial contract amount</dt><dd class="col-sm-8 col-lg-9"><strong>{{\App\Support\Money::format($plan->original_purchase_balance - $previousPaid)}}</strong></dd>
        <dt class="col-12"><hr></dt>
        <dt class="col-sm-4 col-lg-3">Property</dt><dd class="col-sm-8 col-lg-9">{{ $plan->title }}</dd>
        <dt class="col-sm-4 col-lg-3">Additional details</dt><dd class="col-sm-8 col-lg-9">{{ $plan->asset_description ?: 'None' }}</dd>
        <dt class="col-sm-4 col-lg-3">Monthly payment</dt><dd class="col-sm-8 col-lg-9">{{\App\Support\Money::format($plan->customary_monthly_payment)}}</dd>
        <dt class="col-sm-4 col-lg-3">Monthly service fee</dt><dd class="col-sm-8 col-lg-9">+ {{\App\Support\Money::format($plan->monthly_service_fee)}}</dd>
        <dt class="col-sm-4 col-lg-3">Total monthly payment</dt><dd class="col-sm-8 col-lg-9"><strong>{{\App\Support\Money::format($plan->customary_monthly_payment + $plan->monthly_service_fee)}}</strong></dd>
        <dt class="col-sm-4 col-lg-3">Invoice day</dt><dd class="col-sm-8 col-lg-9">Day {{ $plan->monthly_due_day }} of each month</dd>
        @if($terms = $plan->currentBillingTerms)
        @php
            $issueDate = \Illuminate\Support\Carbon::create(2000, 1, $terms->invoice_day);
            $dueDate = $issueDate->copy()->addDays($terms->due_days_after_issue);
            $stageOneDate = $dueDate->copy()->addDays($terms->stage_one_days_late);
            $dateLabel = function ($date) use ($issueDate) {
                $months = (($date->year - $issueDate->year) * 12) + ($date->month - $issueDate->month);
                return $date->format('jS').($months === 0 ? '' : ($months === 1 ? ' of the following month' : ' of the month '.$months.' months later'));
            };
            $feeLabel = fn ($type, $fixed, $rate, $minimum) => $type->value === 'fixed'
                ? \App\Support\Money::format($fixed)
                : rtrim(rtrim(number_format((float) $rate, 4), '0'), '.').'%'.($minimum > 0 ? ' (minimum '.\App\Support\Money::format($minimum).')' : '');
        @endphp
        <dt class="col-sm-4 col-lg-3">Billing schedule</dt>
        <dd class="col-sm-8 col-lg-9">
            Invoiced on the <strong>{{$dateLabel($issueDate)}}</strong>, must be paid by the <strong>{{$dateLabel($dueDate)}}</strong>.
            After a <strong>{{$terms->grace_days}}-day grace period</strong>, a <strong>{{$feeLabel($terms->stage_one_fee_type,$terms->stage_one_fixed_amount,$terms->stage_one_percentage_rate,$terms->stage_one_minimum_amount)}}</strong> late fee may be assessed on the <strong>{{$dateLabel($stageOneDate)}}</strong> if unpaid.
            @if($terms->stage_two_enabled)
                @php
                    $stageTwoDate = $dueDate->copy()->addDays($terms->stage_two_days_late);
                @endphp
                A second <strong>{{$feeLabel($terms->stage_two_fee_type,$terms->stage_two_fixed_amount,$terms->stage_two_percentage_rate,$terms->stage_two_minimum_amount)}}</strong> late fee may be assessed on the <strong>{{$dateLabel($stageTwoDate)}}</strong> if unpaid.
            @endif
        </dd>
        @endif
        <dt class="col-sm-4 col-lg-3">Contract start</dt><dd class="col-sm-8 col-lg-9">{{ $plan->plan_start_date?->format('M j, Y') }}</dd>
        @if($plan->first_scheduled_invoice_date)<dt class="col-sm-4 col-lg-3">First recurring invoice date</dt><dd class="col-sm-8 col-lg-9">{{$plan->first_scheduled_invoice_date->format('M j, Y')}}</dd>@endif
        <dt class="col-sm-4 col-lg-3">Notes</dt><dd class="col-sm-8 col-lg-9">{{ $plan->notes ?: 'None' }}</dd>
        <dt class="col-sm-4 col-lg-3">Estimated payoff</dt><dd class="col-sm-8 col-lg-9"><strong>{{ $estimatedPayoff }}</strong><span class="d-block text-muted small">Based on the current principal balance and payment schedule.</span></dd>

    </dl>
</div>

@php $contractDocuments=$plan->contractDocuments->whereNull('deleted_at')->sortByDesc('created_at'); @endphp
@if($contractDocuments->isNotEmpty())
<div class="admin-next-card mt-4">
    <div class="d-flex flex-wrap justify-content-between gap-2"><div><h2 class="mb-1">Generated contracts</h2><p class="text-muted mb-0">Private temporary files. Download and store them securely; LandPay deletes them after 30 days.</p></div><span class="dashboard-status status-draft">Temporary</span></div>
    <div class="table-responsive mt-3"><table class="table align-middle mb-0"><thead><tr><th>Contract</th><th>Created</th><th>Expires</th><th>Downloaded</th><th class="text-end">Actions</th></tr></thead><tbody>
    @foreach($contractDocuments as $document)
    <tr>
        <td>{{$document->name}}<span class="d-block small text-muted">Template: {{$document->template_name}}</span></td>
        <td>{{$document->created_at->format('M j, Y g:i A')}}</td>
        <td>{{$document->expires_at->format('M j, Y g:i A')}}</td>
        <td>{{$document->downloaded_at?->format('M j, Y g:i A') ?: 'Not yet'}}</td>
        <td class="text-end"><div class="d-inline-flex gap-2"><a class="btn btn-sm btn-outline-brand" href="{{route('admin.contract-documents.download',$document)}}">Download</a><form method="post" action="{{route('admin.contract-documents.destroy',$document)}}" onsubmit="return confirm('Delete this generated contract now?');">@csrf @method('DELETE')<button class="btn btn-sm btn-outline-danger">Delete</button></form></div></td>
    </tr>
    @endforeach
    </tbody></table></div>
</div>
@endif

<div class="admin-next-card mt-4">
    <div class="d-flex flex-wrap justify-content-between gap-2"><h2>Clients</h2>
    @if(in_array($plan->status,['draft','active','paused'],true))
    <div class="d-flex flex-wrap gap-2"><a class="btn btn-outline-brand" href="{{ route('admin.plans.co-clients.create',$plan) }}">Add co-client</a><a class="btn btn-outline-brand" href="{{ route('admin.contract-setups.edit',$plan) }}">Revise setup &amp; regenerate contracts</a></div>
    @endif
    </div>
    <div class="mt-3">

    @forelse($plan->memberships->whereNull('effective_to') as $membership)
        <div class="mb-3">
        <a class="dashboard-client-link" href="{{ route('admin.clients.show',$membership->client) }}">{{ $membership->client->organization_name ?: trim($membership->client->first_name.' '.$membership->client->last_name) }}</a> <span class="text-muted">&mdash; {{ str($membership->role)->replace('_',' ')->title() }}</span>
        @if($membership->role === 'co_client' && in_array($plan->status,['draft','active','paused'],true))
        <details class="mt-2"><summary class="text-danger">Remove from plan</summary>
            <form class="mt-2" method="post" action="{{ route('admin.plans.co-clients.destroy',[$plan,$membership->id]) }}" onsubmit="return confirm('Remove this co-client from this plan now and hide their shared documents for this plan?');">
                @csrf @method('DELETE')
                <p class="small text-muted">Plan access ends immediately and documents for this client and plan become not shared. Their login, other plans, messages, and existing invoice links remain available. Admin retains all records and can share documents again.</p>
                <label class="form-label" for="removal-reason-{{$membership->id}}">Reason for removal</label>
                <input class="form-control" id="removal-reason-{{$membership->id}}" name="reason" maxlength="500" value="{{ old('reason') }}" required>
                <div class="d-flex flex-wrap gap-2 mt-2"><button class="btn btn-outline-danger" name="next" value="plan">Remove co-client</button><button class="btn btn-outline-danger" name="next" value="contracts">Remove and revise contracts</button></div>
            </form>
        </details>
        @endif
        </div>
    @empty
        <p class="text-muted mb-0">No current clients are associated with this plan.</p>
    @endforelse
    @if($plan->memberships->whereNotNull('effective_to')->isNotEmpty())
    <details class="mt-3"><summary>Former clients</summary>
        @foreach($plan->memberships->whereNotNull('effective_to') as $membership)
        <p class="mt-2 mb-0"><a href="{{ route('admin.clients.show',$membership->client) }}">{{ $membership->client->organization_name ?: trim($membership->client->first_name.' '.$membership->client->last_name) }}</a> &mdash; {{ str($membership->role)->replace('_',' ')->title() }}; removed {{ $membership->effective_to->format('M j, Y') }}<span class="d-block small text-muted">{{ $membership->end_reason }}</span></p>
        @endforeach
    </details>
    @endif
    </div>
</div>

@include('property.card',['propertyPlan'=>$plan,'admin'=>true])
@include('improvements.card',['admin'=>true])

<div class="admin-next-card mt-4">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2"><div><h2 class="mb-1">Invoices</h2><p class="text-muted mb-0">All invoices issued for this plan.</p></div><div class="d-flex flex-wrap gap-2"><a class="btn btn-outline-brand" href="{{route('admin.plans.invoices.create',$plan)}}">Review/Issue next</a><a class="btn btn-outline-brand" href="{{route('admin.plans.invoices.manual.create',$plan)}}">Create invoice</a></div></div>
    @php
        $sortedInvoices = $plan->invoices->sortByDesc('issue_date');
        $currentInvoices = $sortedInvoices->reject(fn ($invoice) => $invoice->status->value === 'voided');
        $voidedInvoices = $sortedInvoices->filter(fn ($invoice) => $invoice->status->value === 'voided');
    @endphp
    <div class="table-responsive mt-3"><table class="table align-middle"><thead><tr><th>Invoice</th><th>Dated</th><th>Due</th><th>Status</th><th>Delivery</th><th class="text-end">Original amount</th></tr></thead><tbody>
    @forelse($currentInvoices as $invoice)
    @php
        $invoiceSentAt = $invoice->emailDeliveries->where('template_slug', 'invoice-email')->where('status', 'sent')->sortByDesc('sent_at')->first()?->sent_at;
    @endphp
    <tr><td><a class="dashboard-plan-link" href="{{route('admin.invoices.show',$invoice)}}">{{$invoice->invoice_number}}</a></td><td>{{$invoice->issue_date->format('M j, Y')}}</td><td>{{$invoice->due_date->format('M j, Y')}}</td><td><span class="dashboard-status status-{{str($invoice->status->value)->replace('_','-')}}">{{$invoice->status->value === 'issued' && $invoice->issue_date->isFuture() ? 'Scheduled' : str($invoice->status->value)->replace('_',' ')->title()}}</span></td><td>@if($invoice->first_viewed_at)<span class="invoice-delivery-marker is-viewed" title="First viewed {{$invoice->first_viewed_at->format('M j, Y \a\t g:i A')}}">Viewed</span>@elseif($invoiceSentAt)<span class="invoice-delivery-marker is-sent" title="Sent {{$invoiceSentAt->format('M j, Y \a\t g:i A')}}">Sent</span>@else<span class="invoice-delivery-marker is-unsent" title="No invoice email or client view recorded">Not sent</span>@endif</td><td class="money-cell">{{\App\Support\Money::format($invoice->items->sum('amount'))}}</td></tr>
    @empty
    <tr><td colspan="6" class="dashboard-empty"><strong>No current invoices</strong><span>Review and issue the next invoice when ready.</span></td></tr>
    @endforelse
    @if($voidedInvoices->isNotEmpty())
    <tr><td colspan="6" class="pt-4 pb-2 border-bottom"><strong>Voided / Inactive invoices</strong><span class="d-block text-muted small">Retained for account history; these amounts are not currently due.</span></td></tr>
    @foreach($voidedInvoices as $invoice)
    @php
        $invoiceSentAt = $invoice->emailDeliveries->where('template_slug', 'invoice-email')->where('status', 'sent')->sortByDesc('sent_at')->first()?->sent_at;
    @endphp
    <tr class="text-muted"><td><a class="dashboard-plan-link" href="{{route('admin.invoices.show',$invoice)}}">{{$invoice->invoice_number}}</a></td><td>{{$invoice->issue_date->format('M j, Y')}}</td><td>{{$invoice->due_date->format('M j, Y')}}</td><td><span class="dashboard-status status-voided">Voided</span></td><td>@if($invoice->first_viewed_at)<span class="invoice-delivery-marker is-viewed" title="First viewed {{$invoice->first_viewed_at->format('M j, Y \a\t g:i A')}}">Viewed</span>@elseif($invoiceSentAt)<span class="invoice-delivery-marker is-sent" title="Sent {{$invoiceSentAt->format('M j, Y \a\t g:i A')}}">Sent</span>@else<span class="invoice-delivery-marker is-unsent" title="No invoice email or client view recorded">Not sent</span>@endif</td><td class="money-cell">{{\App\Support\Money::format($invoice->items->sum('amount'))}}</td></tr>
    @endforeach
    @endif
    </tbody></table></div>
</div>

<div class="admin-next-card mt-4">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2"><div><h2 class="mb-1">Payments</h2><p class="text-muted mb-0">Posted payments and reversals remain visible.</p></div><a class="btn btn-outline-brand" href="{{route('admin.plans.payments.create',$plan)}}">Record payment</a></div>
    <div class="table-responsive mt-3"><table class="table align-middle"><thead><tr><th>Date</th><th>Payer</th><th>Purpose</th><th>Method</th><th>Status</th><th class="text-end">Amount</th></tr></thead><tbody>
    @if($payments->isEmpty())
    <tr><td colspan="6" class="dashboard-empty"><strong>No payments yet</strong><span>Record the first payment when funds are received.</span></td></tr>
    @else
    @foreach($payments as $payment)
    @php
        $invoiceAllocations = $payment->invoiceAllocations();
        $hasAdditional = $payment->hasAdditionalAllocation();
        $isReversed = (bool) $payment->financialTransaction->reversedBy;
    @endphp
    <tr>
        <td><a class="dashboard-plan-link" href="{{route('admin.payments.show',$payment)}}">{{$payment->received_date->format('M j, Y')}}</a></td>
        <td>{{ $payment->payer?->organization_name ?: trim(($payment->payer?->first_name ?? '').' '.($payment->payer?->last_name ?? '')) ?: 'Not specified' }}</td>
        <td>
            @if($invoiceAllocations->isNotEmpty())
                {{ $invoiceAllocations->count() > 1 ? 'Invoices' : 'Invoice' }}
                @foreach($invoiceAllocations as $allocation)
                    <a class="dashboard-plan-link" href="{{route('admin.invoices.show',$allocation->invoice)}}">{{$allocation->invoice->invoice_number}}</a>{{!$loop->last ? ',' : ''}}
                @endforeach
                payment
                @if($isReversed)
                    reversal
                @elseif($hasAdditional)
                    + additional
                @endif
            @else
                {{$isReversed ? 'Additional payment reversal' : $payment->purposeLabel()}}
            @endif
        </td>
        <td>{{str($payment->payment_method->value)->replace('_',' ')->title()}}</td>
        <td>@if($payment->financialTransaction->reversedBy)<span class="dashboard-status status-closed">Reversed</span>@else<span class="dashboard-status status-current">Posted</span>@endif</td>
        <td class="money-cell">{{\App\Support\Money::format($payment->gross_amount)}}</td>
    </tr>
    @endforeach
    @endif

    </tbody></table></div>
</div>

<div class="admin-next-card mt-4">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
        <div><h2 class="mb-1">Plan Amendment history</h2><p class="text-muted mb-0">Current and previous billing terms are retained below.</p></div>
        <span class="badge text-bg-light">{{ $plan->billingTerms->count() }} {{ str('version')->plural($plan->billingTerms->count()) }}</span>
    </div>
    <div class="table-responsive mt-3">
        <table class="table align-middle amendment-history-table">
            <thead><tr><th>Version</th><th>Effective period</th><th>Monthly payment</th><th>Service fee</th><th>Total monthly</th><th>Invoice day</th><th>Changed by</th><th>Reason</th></tr></thead>
            <tbody>
            @foreach($plan->billingTerms->sortByDesc('effective_from') as $term)
                <tr>
                    <td>@if($term->effective_to === null)<span class="dashboard-status status-current">Current</span>@else<span class="dashboard-status status-closed">Expired</span>@endif</td>
                    <td class="text-nowrap">{{ $term->effective_from->format('M j, Y') }} &mdash; {{ $term->effective_to?->format('M j, Y') ?? 'Present' }}</td>
                    <td>{{\App\Support\Money::format($term->scheduled_payment_amount)}}</td>
                    <td>{{\App\Support\Money::format($term->monthly_service_fee)}}</td>
                    <td><strong>{{\App\Support\Money::format($term->scheduled_payment_amount + $term->monthly_service_fee)}}</strong></td>
                    <td>Day {{ $term->invoice_day }}</td>
                    <td>{{ $term->createdBy?->name ?? 'System' }}</td>
                    <td>{{ $plan->billingTerms->sortBy('effective_from')->first()?->is($term) ? 'Original terms' : ($term->reason ?: '—') }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>

</div>
@endif
</div></section>
@if($nextPayableInvoice)@include('admin.shared.pay-invoice-full-modal',['invoice'=>$nextPayableInvoice,'returnTo'=>'plan'])@endif
@if($clientCredit > 0 && $creditTransferPlans->isNotEmpty())
<div class="modal fade" id="transfer-credit" tabindex="-1" aria-labelledby="transfer-credit-title" aria-hidden="true"><div class="modal-dialog"><div class="modal-content">
<form method="post" action="{{ route('admin.plans.account-credit.transfer', $plan) }}">@csrf
<input type="hidden" name="transfer_token" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
<div class="modal-header"><h2 class="modal-title fs-5" id="transfer-credit-title">Transfer unapplied credit</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
<div class="modal-body">
<p>From <strong>{{ $plan->plan_number }} — {{ $plan->title }}</strong><br>Available: <strong>{{ \App\Support\Money::format($clientCredit) }}</strong></p>
<label class="form-label" for="credit-destination">Destination plan / property</label>
<select class="form-select mb-3" id="credit-destination" name="destination_plan_id" required><option value="">Select a plan</option>@foreach($creditTransferPlans as $destination)<option value="{{ $destination->id }}">{{ $destination->plan_number }} — {{ $destination->title }}</option>@endforeach</select>
<label class="form-label" for="credit-amount">Amount to transfer</label>
<input class="form-control" id="credit-amount" name="amount" type="number" min="0.01" step="0.01" max="{{ number_format($clientCredit / 100, 2, '.', '') }}" required>
<p class="small text-muted mt-3 mb-0">Credit remains unapplied on the destination plan. You can apply it to invoices there.</p>
</div><div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-brand">Confirm transfer</button></div>
</form></div></div></div>
@endif
@include('admin.plans.partials.apply-account-credit-modal')
@include('admin.reports.partials.sale-completion-modal', ['sale'=>app(\App\Services\CompletedSalesService::class)->row($plan)])
@endsection
