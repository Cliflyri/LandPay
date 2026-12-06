<div class="admin-next-card mb-4 {{$notices->isEmpty() ? 'd-none' : ''}}" id="admin-notices" data-admin-notices data-admin-notices-revision="{{sha1($notices->pluck('updated_at', 'id')->toJson())}}">
    <div class="d-flex align-items-center gap-4"><h2 class="mb-0">Notices</h2><span class="dashboard-status status-due position-relative" style="top: 8px;">{{$notices->count()}} open</span></div>
    @foreach($notices as $notice)
        <div class="amendment-entry"><div class="amendment-entry-heading"><div @if($notice->type === 'payment_plan_automatically_resumed') style="flex: 1 1 28rem; min-width: 0;" @endif>
            @if($notice->type === 'closing_submission' || $notice->secureMessageThread?->plan_closing_id)
                @include('closing.notice-heading', ['noticeClient'=>$notice->client, 'noticePlan'=>$notice->paymentPlan ?? $notice->secureMessageThread?->paymentPlan])
            @else
                <strong>{{$notice->title}}</strong>
            @endif
            @if($notice->type === 'public_payment_plan_reversed')
                <p class="mb-0">@include('admin.public-payments.reversal-notice')</p>
            @elseif($notice->type === 'portal_invitation_accepted' && $notice->client)
                @php($invitationParts = explode(' - ', $notice->message, 2))
                <p class="mb-0"><a href="{{ route('admin.clients.show', $notice->client) }}">{{ $invitationParts[0] }}</a>@if(isset($invitationParts[1])) - {{ $invitationParts[1] }}@endif</p>
            @elseif($notice->type === 'billing_automation_failure')
                @include('shared.billing-failure-notice')
            @elseif($notice->type === 'purchase_interest' && $notice->client && $notice->paymentPlan)
                <p class="mb-0"><a href="{{ route('admin.clients.show', $notice->client) }}">{{ $notice->client->organization_name ?: trim($notice->client->first_name.' '.$notice->client->last_name) }}</a> would like information on another purchase.</p>
                <p class="small mb-0">Completed property: <a href="{{ route('admin.plans.show', $notice->paymentPlan) }}">{{ $notice->paymentPlan->plan_number }} &middot; {{ $notice->paymentPlan->title }}</a></p>
            @elseif($notice->type === 'payment_plan_automatically_resumed' && $notice->paymentPlan && preg_match('/ automatically resumed effective (.+?)\. (.+)$/s', $notice->message, $resumeParts))
                @php($resumeClient = $notice->client ?? $notice->paymentPlan->memberships()->where('role', 'primary')->whereNull('effective_to')->whereDate('effective_from', '<=', today())->first()?->client)
                <p class="mb-0">@if($resumeClient)<a href="{{route('admin.clients.show',$resumeClient)}}">{{$resumeClient->organization_name ?: trim($resumeClient->first_name.' '.$resumeClient->last_name)}}</a> plan @else Plan @endif<a href="{{route('admin.plans.show',$notice->paymentPlan)}}">{{$notice->paymentPlan->plan_number}}</a> automatically resumed effective {{$resumeParts[1]}}.<br>{{ $resumeParts[2] }}</p>
            @elseif($notice->type === 'shared_document_uploaded' && $notice->client && $notice->sharedDocument)
                <p class="mb-0"><a href="{{route('admin.clients.show',$notice->client)}}">{{$notice->client->organization_name ?: trim($notice->client->first_name.' '.$notice->client->last_name)}}</a> uploaded
                    <a href="{{route(in_array($notice->sharedDocument->mime,['application/pdf','image/jpeg','image/png'],true) ? 'admin.documents.preview' : 'admin.documents.download',$notice->sharedDocument)}}" @if(in_array($notice->sharedDocument->mime,['application/pdf','image/jpeg','image/png'],true)) data-document-preview="{{route('admin.documents.preview',$notice->sharedDocument)}}" data-document-name="{{$notice->sharedDocument->name}}" @endif>{{$notice->sharedDocument->name}}</a>.
                </p>
            @elseif($notice->type === 'invoice_first_viewed' && $notice->client && $notice->invoice)
                @php($noticeClientName = $notice->client->organization_name ?: trim($notice->client->first_name.' '.$notice->client->last_name))
                <p class="mb-0"><a href="{{route('admin.clients.show',$notice->client)}}">{{$noticeClientName}}</a> first viewed invoice
                    <a href="{{route('admin.invoices.show',$notice->invoice)}}">{{$notice->invoice->invoice_number}}</a>
                    on {{$notice->invoice->first_viewed_at?->format('M j, Y \a\t g:i A') ?? $notice->created_at->format('M j, Y \a\t g:i A')}}.
                </p>
            @elseif($notice->type === 'client_payment_announced' && $notice->client && $notice->paymentIntent?->paymentPlan)
                @php($intent = $notice->paymentIntent)
                <p class="mb-0"><a href="{{route('admin.clients.show',$notice->client)}}">{{$notice->client->organization_name ?: trim($notice->client->first_name.' '.$notice->client->last_name)}}</a> intends to pay {{\App\Support\Money::format($intent->amount)}} by {{app(\App\Services\PaymentMethodConfigurationService::class)->method($intent->method)['name']}} for plan <a href="{{route('admin.plans.show',$intent->paymentPlan)}}">{{$intent->paymentPlan->plan_number}}</a>. Intended application: {{$intent->invoice_id ? 'invoice '.$intent->invoice?->invoice_number : 'all open invoices, oldest due first'}}.</p>
            @elseif($notice->type === 'online_payment_received' && $notice->client && $notice->paymentIntent?->payment)
                <p class="mb-0"><a href="{{route('admin.clients.show',$notice->client)}}">{{trim($notice->client->first_name.' '.$notice->client->last_name)}}</a> paid <a href="{{route('admin.payments.show',$notice->paymentIntent->payment)}}">{{\App\Support\Money::format($notice->paymentIntent->amount)}}</a>@if($notice->paymentIntent->paymentPlan) for plan <a href="{{route('admin.plans.show',$notice->paymentIntent->paymentPlan)}}">{{$notice->paymentIntent->paymentPlan->plan_number}}</a>@endif by {{str($notice->paymentIntent->provider)->title()}} on {{$notice->paymentIntent->payment->received_date->format('M j, Y')}}. Payment posted successfully.</p>
            @elseif($notice->type === 'draft_contract_setup' && $notice->client && $notice->paymentPlan)
                @php($noticeClientName = $notice->client->organization_name ?: trim($notice->client->first_name.' '.$notice->client->last_name))
                <p class="mb-0"><a href="{{route('admin.clients.show',$notice->client)}}">{{$noticeClientName}}</a> has draft plan
                    <a href="{{route('admin.plans.show',$notice->paymentPlan)}}">{{$notice->paymentPlan->plan_number}}</a> awaiting activation.
                </p>
                <p class="mb-0">{{ $notice->type === 'closing_submission' ? \App\Models\PlanClosing::currentStepWording($notice->message) : $notice->message }}</p>
            @else
                <p class="mb-0">{{ $notice->type === 'closing_submission' ? \App\Models\PlanClosing::currentStepWording($notice->message) : $notice->message }}</p>
            @endif
            @if($notice->paymentIntent?->overpayment_disposition)<p class="mb-0 mt-1"><strong>Client overpayment instruction:</strong> {{$notice->paymentIntent->overpayment_disposition === 'next_invoice_credit' ? 'Keep extra as account credit.' : 'Apply extra to principal.'}}</p>@endif
            @if(filled($notice->paymentIntent?->client_note))
                <div class="mt-1"><strong>Client notes:</strong><div style="white-space: pre-wrap; overflow-wrap: anywhere;">{{ $notice->paymentIntent->client_note }}</div></div>
            @endif
        </div><div class="d-flex align-items-start gap-2 flex-shrink-0">
            @if($notice->public_payment_id)<a class="btn btn-sm btn-outline-brand" href="{{route('admin.public-payments.show',$notice->publicPayment)}}">View public payment</a>
            @elseif($notice->type === 'landinvest_repayment_import')
                <a class="btn btn-sm btn-outline-brand" href="{{ route('admin.landinvest.import') }}">View LandInvest import</a>
            @elseif($notice->type === 'closing_submission' && $notice->paymentPlan)
                <a class="btn btn-sm btn-outline-brand" href="{{route('admin.plans.show',$notice->paymentPlan)}}#closing">Review closing</a>
            @elseif($notice->improvementUpdate)
                <a class="btn btn-sm btn-outline-brand" href="{{route('admin.improvements.show',$notice->improvementUpdate->improvement)}}#update-{{$notice->improvement_update_id}}">Open improvement</a>
            @elseif($notice->type === 'shared_document_uploaded')
                @if($notice->sharedDocument)<a class="btn btn-sm btn-outline-brand" href="{{route(in_array($notice->sharedDocument->mime,['application/pdf','image/jpeg','image/png'],true) ? 'admin.documents.preview' : 'admin.documents.download',$notice->sharedDocument)}}" @if(in_array($notice->sharedDocument->mime,['application/pdf','image/jpeg','image/png'],true)) data-document-preview="{{route('admin.documents.preview',$notice->sharedDocument)}}" data-document-name="{{$notice->sharedDocument->name}}" @endif>Open document</a>@else<span class="small text-muted">Document unavailable</span>@endif
            @elseif($notice->changeRequest)<a class="btn btn-sm btn-brand" href="{{route('admin.client-change-requests.show',$notice->changeRequest)}}">Review</a>
            @elseif($notice->type === 'square_payment_anomaly' && $notice->paymentIntent?->payment)<a class="btn btn-sm btn-brand" href="{{route('admin.payments.show',$notice->paymentIntent->payment)}}">Review payment</a>
            @elseif($notice->paymentIntent?->status === 'announced')<a class="btn btn-sm btn-brand" href="{{route('admin.payment-intents.receive',$notice->paymentIntent)}}">Receive payment</a>
            @elseif($notice->secureMessageThread)<a class="btn btn-sm btn-outline-brand" href="{{route('admin.messages.show',$notice->secureMessageThread)}}">Open message</a>
            @elseif($notice->invoice)<a class="btn btn-sm btn-outline-brand" href="{{route('admin.invoices.show',$notice->invoice)}}">Open invoice</a>
            @elseif($notice->paymentPlan)<a class="btn btn-sm btn-outline-brand" href="{{route('admin.plans.show',$notice->paymentPlan)}}">Open plan</a>
            @elseif($notice->client)<a class="btn btn-sm btn-outline-brand" href="{{route('admin.clients.show',$notice->client)}}">Open client</a>@endif
            <form method="post" action="{{route('admin.notices.dismiss',$notice)}}">@csrf<button class="btn btn-sm btn-outline-brand">Dismiss</button></form>
        </div></div></div>
    @endforeach
</div>
