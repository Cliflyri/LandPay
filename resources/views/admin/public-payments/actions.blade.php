<section class="mt-4 pt-3 border-top">
<h3>Payment actions</h3>
@if($actionWarning)<p class="alert alert-warning">{{$actionWarning}}</p>
@elseif($squareStatus)<p>Original charge: <strong>{{str($squareStatus)->replace('_',' ')->title()}}</strong></p>
@else<p>No Square payment ID is saved. An automatic action is unavailable.</p>@endif
@if($availableAction)
@php($isRefund = $availableAction === 'refund')
<button type="button" class="btn btn-outline-danger" data-bs-toggle="modal" data-bs-target="#public-payment-action">
    {{$isRefund ? 'Refund payment' : 'Cancel authorization'}}
</button>
<div class="modal fade" id="public-payment-action" tabindex="-1" aria-labelledby="public-payment-action-title" aria-hidden="true">
<div class="modal-dialog"><div class="modal-content">
<form method="post" action="{{route('admin.public-payments.action',[$payment,$availableAction])}}">
@csrf
<div class="modal-header"><h4 class="modal-title" id="public-payment-action-title">{{$isRefund ? 'Confirm full refund' : 'Confirm authorization cancellation'}}</h4><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
<div class="modal-body">
<p><strong>{{$payment->payer_name}}</strong><br>{{$payment->payer_email}}</p>
<p>Amount: <strong>{{\App\Support\Money::format($payment->amount)}}</strong><br>Reference: {{$payment->uuid}}</p>
<p>{{$isRefund ? 'This returns the full payment, including the processing fee, to the original card. It cannot be undone.' : 'This cancels the uncaptured authorization. The bank may take time to remove the pending hold.'}}</p>
<label class="form-label" for="action-reason">Reason (saved with this action)</label>
<input class="form-control mb-3" id="action-reason" name="reason" maxlength="192" required value="{{old('reason')}}">
<label class="form-label" for="action-confirmation">Type {{strtoupper($availableAction)}} to confirm</label>
<input class="form-control" id="action-confirmation" name="confirmation" pattern="{{strtoupper($availableAction)}}" required autocomplete="off">
</div>
<div class="modal-footer"><button type="button" class="btn btn-outline-brand" data-bs-dismiss="modal">Go back</button><button type="submit" class="btn btn-danger">{{$isRefund ? 'Confirm full refund' : 'Confirm cancellation'}}</button></div>
</form>
</div></div>
</div>
@elseif($squareStatus && !$actionWarning)
<p class="text-muted">No new cancel or full-refund action is available. Any recorded action is shown below.</p>
@endif
@foreach($payment->actions as $action)
<div class="border rounded p-3 mt-3">
<p class="mb-1"><strong>
@if($action->type === 'refund' && $action->status === 'pending')
Refund accepted &mdash; processing at Square
@else
{{ucfirst($action->type)}}: {{str($action->status)->replace('_',' ')->title()}}
@endif
</strong> &mdash; {{\App\Support\Money::format($action->amount)}}</p>
<p class="mb-1">{{$action->result}}</p>
<p class="mb-1">Requested by {{$action->admin_name}} on {{$action->created_at->format('M j, Y g:i A')}}. Reason: {{$action->reason}}</p>
@if($action->completed_at)<p class="mb-1">Completed: {{$action->completed_at->format('M j, Y g:i A')}}</p>@endif
<p class="mb-1">Action reference: {{$action->uuid}}</p>
@if($action->provider_refund_id)<p class="mb-0">Square refund: {{$action->provider_refund_id}}</p>@endif
@if($action->status === 'unknown' && $action->attempts >= 5)<p class="mb-0 text-danger">Automatic submission retries stopped. Verify this action in Square before taking further action.</p>@endif
</div>
@endforeach
</section>
