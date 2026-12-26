<div class="modal fade" id="record-tithe" tabindex="-1" aria-labelledby="record-tithe-title" aria-hidden="true"><div class="modal-dialog"><div class="modal-content">
<form method="post" action="{{ route('admin.tithing.store') }}">@csrf
<input type="hidden" name="submission_key" value="{{ old('submission_key', (string)\Illuminate\Support\Str::uuid()) }}">
<div class="modal-header"><h2 class="modal-title h5" id="record-tithe-title">Record Tithe</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
<div class="modal-body">
@if($errors->hasAny(['amount','submission_key','note']))<div class="alert alert-danger" role="alert">{{ $errors->first('amount') ?: ($errors->first('submission_key') ?: $errors->first('note')) }}</div>@endif
@if($summary['pending'])<div class="alert alert-warning">Review reversed income in the <a href="{{ route('admin.tithing.index') }}">Tithing Ledger</a> before recording.</div>@endif
<label class="form-label" for="tithe-amount">Amount</label><input id="tithe-amount" name="amount" type="number" min="0.01" step="0.01" required class="form-control" value="{{ old('amount',number_format($summary['balance']/100,2,'.','')) }}">
<p class="small text-muted mt-2">Available: {{ \App\Support\Money::format($summary['balance']) }}. A smaller recording leaves the remainder. An excess amount is saved as additional giving and resets outstanding to $0.</p>
<label class="form-label" for="tithe-note">Note / recipient (optional)</label><textarea class="form-control" id="tithe-note" name="note" maxlength="1000">{{ old('note') }}</textarea></div>
<div class="modal-footer"><button type="button" class="btn btn-outline-brand" data-bs-dismiss="modal">Cancel</button><button class="btn btn-brand px-4 py-2" @disabled($summary['pending']>0)>Record Tithe</button></div></form>
</div></div></div>
@if($errors->hasAny(['amount','submission_key','note']))
@push('scripts')
<script>bootstrap.Modal.getOrCreateInstance(document.getElementById('record-tithe')).show();</script>
@endpush
@endif
