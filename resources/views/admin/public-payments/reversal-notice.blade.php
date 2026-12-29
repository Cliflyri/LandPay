All active plan allocations were reversed after Square accepted the refund.
@if($notice->publicPayment)
@foreach($notice->publicPayment->applications as $application)
@php($planPayment = $application->payment)
<a href="{{ route('admin.payments.show', $planPayment) }}">Plan payment {{ \App\Support\Money::format($application->amount) }}</a>
@if($planPayment->payer_client_id)<a href="{{ route('admin.clients.show', $planPayment->payer_client_id) }}">Client</a>@endif
<a href="{{ route('admin.plans.show', $planPayment->financialTransaction->payment_plan_id) }}">{{ $planPayment->financialTransaction->paymentPlan->plan_number }}</a>
@endforeach
<a href="{{ route('admin.public-payments.show', $notice->publicPayment) }}">View public payment and allocation history</a>
@endif
