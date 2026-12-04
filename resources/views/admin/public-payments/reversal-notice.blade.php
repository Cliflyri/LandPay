<span>
@if($notice->client)<a href="{{ route('admin.clients.show', $notice->client) }}">{{ $notice->client->organization_name ?: trim($notice->client->first_name.' '.$notice->client->last_name) }}</a>: @endif
@if($notice->publicPayment?->planPayment)<a href="{{ route('admin.payments.show', $notice->publicPayment->planPayment) }}">Plan payment {{ \App\Support\Money::format($notice->publicPayment->base_amount) }}</a>@else Plan payment @endif
@if($notice->paymentPlan) on <a href="{{ route('admin.plans.show', $notice->paymentPlan) }}">{{ $notice->paymentPlan->plan_number }}</a>@endif
was reversed when Square accepted the @if($notice->publicPayment)<a href="{{ route('admin.public-payments.show', $notice->publicPayment) }}">public payment refund</a>@else public payment refund @endif request, including any processing fee. Check the public payment for the final refund status.
</span>
