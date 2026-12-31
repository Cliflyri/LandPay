@extends('layouts.admin')
@section('title', 'Payment plan dashboard | LandPay')
@section('body_class', 'admin-page')
@section('content')
@include('closing.assets')

<section class="admin-section dashboard-section">
    <div class="container-fluid dashboard-container px-2">


    <div class="admin-heading dashboard-heading">
        <div>
            <h1>Administrator dashboard</h1>
            <p class="mb-0">Review account balances, billing status, and automated reminder activity.</p>
        </div>

        <div class="d-flex flex-column align-items-start align-items-lg-end gap-2">
            <x-tithe-tally :balance="$tithing['balance']" />
        <div class="dashboard-actions">
            <a class="btn btn-outline-brand" href="{{ route('admin.clients.index') }}">Clients</a>
            <a class="btn btn-outline-brand" href="{{ route('admin.settings.index') }}">Settings</a>
            <div class="dropdown">
                <button class="btn btn-sun dropdown-toggle" type="button" id="dashboard-new" data-bs-toggle="dropdown" aria-expanded="false">New&hellip;</button>
                <ul class="dropdown-menu dropdown-menu-end" aria-labelledby="dashboard-new">
                    <li><a class="dropdown-item" href="{{ route('admin.contract-setups.create') }}">Contract setup</a></li>
                    <li><a class="dropdown-item" href="{{ route('admin.plans.create') }}">Payment plan</a></li>
                    <li><a class="dropdown-item" href="{{ route('admin.clients.create') }}">Client</a></li>
                </ul>
            </div>

            <form method="POST" action="{{ route('admin.logout') }}">
                @csrf
                <button class="btn btn-outline-brand">Sign out</button>
            </form>
        </div>
        </div>
    </div>

    @if($tithing['due'])
    <div class="alert alert-warning d-flex flex-wrap justify-content-between align-items-center gap-2" role="status"><div><strong>Tithes ready for review</strong> ? {{ \App\Support\Money::format($tithing['balance']) }} available to record.</div><a class="btn btn-sm btn-outline-brand" href="{{ route('admin.tithing.index') }}">Review / Record Tithe</a></div>
    @endif
    @include('admin.partials.dashboard-reminders')
    @include('admin.partials.dashboard-notices')
    @include('closing.notices')

    <div class="mb-3">
        <h2 class="mb-1">Payment plans</h2>

        <div class="dashboard-summary mb-1" style="margin-top: 0 !important;" aria-label="Portfolio summary">
            <span><strong>{{ $planCount }}</strong> active plans</span>
            <span><strong>{{ $clientCount }}</strong> clients</span>
            <span><strong>{{ $openInvoiceCount }}</strong> open invoices</span>
        </div>

        
    </div>

    @include('admin.plans.partials.filters')

    <div class="dashboard-table-card">
        <div class="table-responsive">
            <table class="table dashboard-table align-middle mb-0">
                <thead>
                    <tr>
                        <th scope="col"><span class="visually-hidden">Actions</span></th>
                        <th scope="col">Client</th>
                        <th scope="col">APN / Plan #</th>
                        <th scope="col">Status</th>
                        <th scope="col" class="text-center dashboard-monthly-column">Monthly</th>
                        <th scope="col" class="text-end">Contract balance</th>
                        <th scope="col">Current Due</th>
                        <th scope="col" class="text-end">Credit</th>
                        <th scope="col">Last reminder</th>
                        <th scope="col">Next reminder</th>
                        <th scope="col">Next invoice</th>
                        <th scope="col">Email</th>
                    </tr>
                </thead>

                <tbody>
                @forelse($plans as $row)

                    @php($statusClass = 'status-' . str($row['operational_status'])->slug())

                    <tr class="dashboard-plan-row {{ $row['ready_to_close'] ? 'ready-to-close' : ($row['plan']->accelerated_testing_mode ? 'test-daily-billing' : '') }}">

                        <td class="dashboard-actions-menu">
                            <div class="dropdown">
                                <button
                                    class="btn btn-sm btn-light dashboard-menu-button"
                                    type="button"
                                    data-bs-toggle="dropdown"
                                    data-bs-boundary="viewport"
                                    aria-expanded="false"
                                    aria-label="Actions for {{ $row['client_name'] }}"
                                >
                                    <span aria-hidden="true">&#8942;</span>
                                </button>

                                <ul class="dropdown-menu dropdown-menu-start">
                                    @if($row['can_close_plan'])
                                    <li><button class="dropdown-item plan-close-menu-item" type="button" data-bs-toggle="modal" data-bs-target="#close-plan-{{ $row['plan']->id }}">Mark plan closed</button></li>
                                    @endif
                                    <li>
                                        <a class="dropdown-item" href="{{ route('admin.plans.show',$row['plan']) }}">
                                            View plan
                                        </a>
                                    </li>

                                    @if($row['balance_invoice'])
                                        <li>
                                            <a class="dropdown-item" href="{{ route('admin.invoices.show',$row['balance_invoice']) }}">
                                                View invoice
                                            </a>
                                        </li>
                                        @if(in_array($row['plan']->status, ['active','paused'], true))<li><button class="dropdown-item" type="button" data-bs-toggle="modal" data-bs-target="#pay-invoice-full-{{$row['balance_invoice']->id}}-dashboard">Pay invoice in full</button></li>@endif
                                    @endif

                                    <li>
                                        <a class="dropdown-item" href="{{ route('admin.plans.payments.create',$row['plan']) }}">
                                            Enter payment
                                        </a>
                                    </li>

                                    @if($row['primary_client']?->portalAccount?->enabled)
                                        <li>
                                            <form method="post" action="{{ route('admin.portal-access.store',$row['primary_client']) }}">
                                                @csrf
                                                <button class="dropdown-item" type="submit">Open client portal</button>
                                            </form>
                                        </li>
                                    @else
                                        <li>
                                            <span class="dropdown-item disabled" aria-disabled="true">Portal not active</span>
                                        </li>
                                    @endif

                                    <li>
                                        <a class="dropdown-item" href="{{ route('admin.plans.invoices.create',$row['plan']) }}">
                                            Review next invoice
                                        </a>
                                    </li>

                                    <li>
                                        <a class="dropdown-item" href="{{ route('admin.plans.invoices.manual.create', $row['plan']) }}">
                                            Create invoice
                                        </a>
                                    </li>

                                    <li>
                                        <a class="dropdown-item" href="{{ route('admin.plans.edit',$row['plan']) }}">
                                            Edit plan
                                        </a>
                                    </li>
                                    <li>
                                        <a class="dropdown-item" href="{{ route('admin.plans.edit',$row['plan']) }}#plan-status">
                                            Change status
                                        </a>
                                    </li>

                                    @if(in_array($row['plan']->status, ['active','paused'], true))
                                        <li>
                                            <a class="dropdown-item" href="{{ route('admin.plans.show',$row['plan']) }}#pause-plan-controls">
                                                {{ $row['plan']->status === 'paused' ? 'Resume plan' : 'Pause plan' }}
                                            </a>
                                        </li>
                                    @endif

                                    @if($row['balance_invoice'] && $row['email'])
                                        <li><hr class="dropdown-divider"></li>
                                        <li>
                                            <form
                                                method="post"
                                                action="{{ route('admin.invoices.reminders.store',$row['balance_invoice']) }}"
                                                data-dashboard-reminder data-reminder-confirm="Send an email reminder to {{ $row['email'] }}? No SMS will be sent."
                                            >
                                                @csrf
                                                <button class="dropdown-item" type="submit">Send Email Reminder</button>
                                            </form>
                                        </li>
                                        @if($row['sms_eligible'])
                                        <li><form method="post" action="{{ route('admin.invoices.reminders.store',$row['balance_invoice']) }}" data-dashboard-reminder data-reminder-confirm="Send email and SMS reminders to this client's invoice recipient?">
                                            @csrf
                                            <input type="hidden" name="include_sms" value="1">
                                            <button class="dropdown-item" type="submit">Send Email + SMS Reminder</button>
                                        </form></li>
                                        @endif
                                    @endif
                                </ul>
                            </div>
                        </td>

                        <td class="text-nowrap">
                            @if($row['primary_client'])
                                <a
                                    class="dashboard-client-link"
                                    href="{{ route('admin.clients.show', $row['primary_client']) }}"
                                >
                                    {{ $row['client_name'] }}
                                </a> @if($row['primary_client']->excluded_from_reports)<span class="badge text-bg-warning">Test client</span>@endif
                            @else
                                <span class="muted-value">{{ $row['client_name'] }}</span>
                            @endif

                            @if($row['co_client_count'] > 0)
                                <span
                                    class="co-client-count"
                                    title="{{ $row['co_client_count'] }} co-client(s)"
                                >
                                    +{{ $row['co_client_count'] }}
                                </span>
                            @endif
                            <div data-reminder-result role="status" aria-live="polite" class="small mt-2 text-wrap" hidden></div>
                        </td>

                        <td class="text-nowrap">
                            <a
                                class="dashboard-plan-link"
                                href="{{ route('admin.plans.show', $row['plan']) }}"
                            >
                                {{ $row['plan']->plan_number }}
                                @include('admin.plans.partials.repayment-status', ['repaymentPlan' => $row['plan']])
                            </a> @if($row['plan']->excluded_from_reports)<span class="badge text-bg-warning">Test plan</span>@endif
                            @if(filled($row['plan']->property_county))<small class="d-block text-muted">County: {{$row['plan']->property_county}}</small>@endif
                        </td>

                        <td>
@include('admin.plans.partials.status-badge', ['badgePlan' => $row['plan'], 'badgeStatus' => $row['operational_status']])
                            @if ($row['ready_to_close'])
<div class="mt-1">
    <a
        href="{{ route('admin.plans.edit', $row['plan']) }}#plan-status"
        class="text-decoration-none"
        title="Change plan status"
    >
        <span class="dashboard-status status-fully-satisfied">
            &#10003; Fully Satisfied
        </span>
    </a>
</div>
                            @endif
                            @include('closing.badge', ['badgePlan'=>$row['plan'], 'closingEligible'=>$row['closing_eligible']])
@if ($row['plan']->accelerated_testing_mode)
                                <div class="mt-1">
                                    <a
                                        href="{{ route('admin.plans.edit', $row['plan']) }}#accelerated_testing_mode"
                                        class="text-decoration-none"
                                        title="Testing mode enabled — click to edit"
                                    >
                                        <span
                                            class="dashboard-status status-due"
                                            title="Accelerated testing mode (daily billing cycle)"
                                        >
                                            TEST: Daily billing
                                        </span>
                                    </a>
                                </div>
                            @endif
                        </td>

                        <td
                            class="money-cell dashboard-monthly-column text-center"
                            title="Monthly payment (principal portion)"
                        >
                            <div class="fw-bold fs-6">
                                {{ \App\Support\Money::format($row['monthly_total']) }}
                            </div>

                            <div class="text-muted small">
                                ({{ \App\Support\Money::format($row['monthly_principal']) }} principal)
                            </div>
                        </td>

                        <td class="money-cell">
                            <span style="font-size: 1rem;">
                                {{ \App\Support\Money::format($row['current_payoff']) }}
                            </span>
                            <span class="text-muted">payoff</span>

                            <span class="d-block text-muted">
                                ({{ \App\Support\Money::format($row['contract_balance']) }} balance)
                            </span>
                        </td>

                        <td class="current-balance-cell {{ $row['current_balance_due'] > 0 ? 'balance-due' : '' }}">
                            <strong class="current-balance-total">
                                {{ \App\Support\Money::format($row['current_balance_due']) }}
                            </strong>

                            @forelse($row['current_balance_items'] as $item)

                                @php($dueDate=$item['due_date'])
                                @php($dueLabel=$dueDate->year === now()->year ? $dueDate->format('n/j') : $dueDate->format('n/j/Y'))
                                @php($isHidden=$loop->index >= 3)
                                @php($isOverdue=$dueDate->isBefore(today()))

                                @if($item['invoice'])
                                    <a
                                        class="current-balance-line {{ $isOverdue ? 'is-overdue' : '' }} {{ $isHidden ? 'd-none' : '' }}"
                                        @if($isHidden)
                                            data-current-balance-hidden="balance-items-{{ $row['plan']->id }}"
                                        @endif
                                        href="{{ route('admin.invoices.show',$item['invoice']) }}"
                                        aria-label="{{ \App\Support\Money::format($item['amount']) }} due {{ $dueDate->format('F j, Y') }} on invoice {{ $item['label'] }}"
                                    >
                                        {{ \App\Support\Money::format($item['amount']) }} due {{ $dueLabel }}
                                    </a>
                                @else
                                    <span
                                        class="current-balance-line {{ $isOverdue ? 'is-overdue' : '' }} {{ $isHidden ? 'd-none' : '' }}"
                                        @if($isHidden)
                                            data-current-balance-hidden="balance-items-{{ $row['plan']->id }}"
                                        @endif
                                        title="First payment due {{ $dueDate->format('F j, Y') }}"
                                    >
                                        {{ \App\Support\Money::format($item['amount']) }} due {{ $dueLabel }}
                                        <span class="visually-hidden">(first payment)</span>
                                    </span>
                                @endif

                            @empty
                                <span class="current-balance-empty">Nothing due</span>
                            @endforelse

                            @if($row['current_balance_items']->count() > 3)
                                @php($hiddenCount=$row['current_balance_items']->count()-3)

                                <button
                                    class="current-balance-more"
                                    type="button"
                                    data-current-balance-toggle="balance-items-{{ $row['plan']->id }}"
                                    data-collapsed-label="+ {{ $hiddenCount }} more {{ $hiddenCount===1?'invoice':'invoices' }}"
                                    data-expanded-label="Show fewer"
                                    aria-expanded="false"
                                >
                                    + {{ $hiddenCount }} more {{ $hiddenCount===1?'invoice':'invoices' }}
                                </button>
                            @endif
                        </td>

                        <td class="money-cell text-end">
                            {{ $row['client_credit'] > 0 ? \App\Support\Money::format($row['client_credit']) : '—' }}
                        </td>

                        <td>
                            <span class="muted-value">
                                {{ $row['reminder_last_sent'] ?? 'Never' }}
                            </span>
                        </td>

                        <td>
                            <span class="muted-value">
                                {{ $row['reminder_next_send'] ?? 'Not scheduled' }}
                            </span>
                        </td>

                        <td>
                            <span class="muted-value">
                                {{ $row['next_invoice'] }}
                            </span>
                        </td>

                        <td>
                            @if($row['email'])
                                <a class="dashboard-email" href="mailto:{{ $row['email'] }}">
                                    {{ $row['email'] }}
                                </a>
                            @else
                                <span class="muted-value">No email</span>
                            @endif
                        </td>

                    </tr>

                @empty

                    <tr>
                        <td colspan="11" class="dashboard-empty">
                            <strong>No plans match these filters.</strong>
                            <span>Change or clear the filters to see other plans.</span>
                        </td>
                    </tr>

                @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="dashboard-pagination">
        {{ $plans->links() }}
    </div>

</div>


</section>

@foreach($plans as $row)@if($row['balance_invoice'] && in_array($row['plan']->status, ['active','paused'], true))@include('admin.shared.pay-invoice-full-modal',['invoice'=>$row['balance_invoice'],'clientName'=>$row['client_name'],'returnTo'=>'dashboard'])@endif @endforeach
@foreach($plans as $row)
    @if($row['can_close_plan'])@include('admin.plans.partials.close-modal', ['closePlan' => $row['plan']])@endif
@endforeach
@include('admin.documents._preview')
@endsection

@push('scripts')
<script src="{{ asset('assets/js/dashboard-reminders.js') }}?v={{ filemtime(public_path('assets/js/dashboard-reminders.js')) }}"></script>
@endpush
