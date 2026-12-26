<div class="modal fade" id="sale-completion-{{ $sale['plan']->id }}" tabindex="-1" aria-labelledby="sale-completion-title-{{ $sale['plan']->id }}" aria-hidden="true"><div class="modal-dialog"><div class="modal-content">
<form method="post" action="{{ route('admin.sale-completion.update',$sale['plan']) }}">@csrf
<div class="modal-header"><h2 class="modal-title h5" id="sale-completion-title-{{ $sale['plan']->id }}">Adjust completion date ? {{ $sale['plan']->plan_number }}</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
<div class="modal-body"><p>Automatic payoff date: <strong>{{ $sale['automatic']?->format('M j, Y') ?? 'Needs review' }}</strong>. This changes sale reporting only.</p>
@if($sale['balance']>0)<div class="alert alert-warning">Purchase balance: {{ \App\Support\Money::format($sale['balance']) }}. Only assign a completion date if the sale is complete despite this balance.</div>@endif
<label class="form-label" for="sale-mode-{{ $sale['plan']->id }}">Reporting treatment</label>
<select class="form-select mb-3" id="sale-mode-{{ $sale['plan']->id }}" name="mode" data-sale-mode>
@foreach(['automatic'=>'Automatic (restore payment-based reporting)','manual'=>'Set Effective Sale Completion Date','deferred'=>'Deferred ? date pending','excluded'=>'Not a completed sale'] as $value=>$label)<option value="{{ $value }}" @selected($sale['mode']===$value)>{{ $label }}</option>@endforeach
</select>
<label class="form-label" for="sale-date-{{ $sale['plan']->id }}">Effective Sale Completion Date</label>
<input class="form-control mb-3" id="sale-date-{{ $sale['plan']->id }}" name="completion_date" type="date" min="1900-01-01" max="2199-12-31" value="{{ $sale['decision']?->completion_date?->toDateString() }}" data-sale-date>
<label class="form-label" for="sale-reason-{{ $sale['plan']->id }}">Reason (required)</label><textarea class="form-control" id="sale-reason-{{ $sale['plan']->id }}" name="reason" maxlength="1000" required>{{ $sale['decision']?->reason }}</textarea>
@if($sale['decision'])<small class="text-muted d-block mt-2">Last changed by {{ $sale['decision']->administrator?->name ?? 'Administrator' }} on {{ $sale['decision']->updated_at->format('M j, Y g:i A') }}.</small>@endif
</div><div class="modal-footer"><button type="button" class="btn btn-outline-brand" data-bs-dismiss="modal">Cancel</button><button class="btn btn-brand">Save reporting decision</button></div>
</form></div></div></div>
@once
@push('scripts')
<script>
document.querySelectorAll('[data-sale-mode]').forEach(function(select){
    function update(){var date=select.form.querySelector('[data-sale-date]');date.disabled=select.value!=='manual';date.required=select.value==='manual';}
    select.addEventListener('change',update);update();
});
</script>
@endpush
@endonce
