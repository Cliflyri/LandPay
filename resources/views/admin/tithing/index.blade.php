@extends('layouts.admin')
@section('title','Tithing Ledger | LandPay')
@section('body_class','admin-page')
@section('content')
<style>
.tithe-accent{border-top:3px solid #c9a34b}
.tithe-ledger tr.tithe-open:nth-child(odd)>td{background:#fff4c7}
.tithe-ledger tr.tithe-open:nth-child(even)>td{background:#ffedab}
.tithe-ledger tr.tithe-closed:nth-child(odd)>td{background:#f1f2f3}
.tithe-ledger tr.tithe-closed:nth-child(even)>td{background:#e4e6e8}
</style>
<section class="admin-section"><div class="container-fluid dashboard-container">
<div class="admin-heading"><div><span class="eyebrow eyebrow-dark">Stewardship &middot; 10%</span><h1>Tithing Ledger</h1><p class="mb-0">Qualifying income received, with processing fees and property taxes excluded.</p></div>
<div class="d-flex gap-2"><a class="btn btn-outline-brand" href="{{ route('admin.actions.index') }}">Admin Actions</a>
@if($summary['started'])<button class="btn btn-sun" data-bs-toggle="modal" data-bs-target="#record-tithe">Record Tithe</button>@endif</div></div>
@if(session('success'))<div class="alert alert-success" role="status">{{ session('success') }}</div>@endif
@if($errors->any())<div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>@endif
@if(!$summary['started'])
<div class="admin-next-card tithe-accent"><h2 class="h4">Start a fresh ledger</h2><p>Start tracking now with $0 outstanding. A one-time estimate of tithe on earlier qualifying income will be saved for reference only.</p><form method="post" action="{{ route('admin.tithing.start') }}">@csrf<button class="btn btn-brand">Start tracking</button></form></div>
@else
<div class="row g-3 mb-4">
@foreach(['Available to Record'=>$summary['balance'],'This Month'=>$summary['month'],'This Year'=>$summary['year'],'Total Since '.\Illuminate\Support\Carbon::parse($summary['state']->started_at)->format('M j, Y')=>$summary['total']] as $label=>$amount)
<div class="col-6 col-xl-3"><div class="admin-next-card tithe-accent h-100 p-3"><div class="text-muted small">{{ $label }}</div><strong class="h3 d-block mt-2">{{ \App\Support\Money::format($amount) }}</strong>
@if($loop->first)<small>Last recorded: {{ $summary['state']->last_recorded_at ? \Illuminate\Support\Carbon::parse($summary['state']->last_recorded_at)->format('M j, Y') : 'Not yet' }}</small>@endif
</div></div>
@endforeach
</div>
<p class="small text-muted">Estimated tithe before tracking began: <strong>{{ \App\Support\Money::format($summary['state']->historical_estimate) }}</strong>. Calculated once from earlier records; historical giving is not tracked. Period cards show original accrual; reviewed reversals are identified below.</p>
@if($summary['pending'])<div class="alert alert-warning">There {{ $summary['pending']==1 ? 'is' : 'are' }} {{ $summary['pending'] }} reversed income {{ $summary['pending']==1 ? 'entry' : 'entries' }} to review before recording. Review removes the entry's remaining accrual and preserves previous tithe recordings.</div>@endif
<h2 class="h4">Income ledger</h2>
<div class="dashboard-table-card table-responsive"><table class="table align-middle mb-0 tithe-ledger"><thead><tr><th>Date</th><th>Source</th><th class="text-end">Qualifying income</th><th class="text-end">Tithe accrued</th><th class="text-end">Available</th><th>Status</th></tr></thead><tbody>
@forelse($entries as $entry)
<tr class="{{ $entry->remaining>0 ? 'tithe-open' : 'tithe-closed' }}"><td class="text-nowrap">{{ $entry->income_date }}</td><td>{{ $entry->description }}<small class="d-block text-muted">Transaction #{{ $entry->financial_transaction_id }}</small></td><td class="text-end">{{ \App\Support\Money::format($entry->income) }}</td><td class="text-end">{{ \App\Support\Money::format($entry->accrued) }}</td><td class="text-end">{{ \App\Support\Money::format($entry->remaining) }}</td><td>
@if($entry->reversal_detected_at && !$entry->reviewed_at)
<form method="post" action="{{ route('admin.tithing.review',$entry->id) }}">@csrf<button class="btn btn-sm btn-outline-brand">Review reversal ? remove {{ \App\Support\Money::format($entry->remaining) }}</button></form>
@elseif($entry->reviewed_at)Reversal reviewed
@elseif($entry->remaining>0){{ $entry->remaining<$entry->accrued ? 'Partly recorded' : 'Unrecorded' }}
@else Recorded @endif
</td></tr>
@empty<tr><td colspan="6" class="text-center text-muted p-4">New qualifying income will appear here.</td></tr>@endforelse
</tbody></table></div><div class="mt-3">{{ $entries->links() }}</div>
<h2 class="h4 mt-4">Tithe recordings</h2><div class="dashboard-table-card table-responsive"><table class="table table-striped mb-0"><thead><tr><th>Recorded</th><th class="text-end">Amount</th><th class="text-end">Additional giving</th><th class="text-end">Balance after</th><th>Note</th></tr></thead><tbody>
@forelse($records as $record)<tr><td>{{ $record->created_at }}</td><td class="text-end">{{ \App\Support\Money::format($record->amount) }}</td><td class="text-end">{{ \App\Support\Money::format(max(0,$record->amount-$record->balance_before)) }}</td><td class="text-end">{{ \App\Support\Money::format($record->balance_after) }}</td><td>{{ $record->note }}</td></tr>
@empty<tr><td colspan="5" class="text-center text-muted p-4">No tithes recorded yet.</td></tr>@endforelse
</tbody></table></div><div class="mt-3">{{ $records->links() }}</div>
<div class="modal fade" id="record-tithe" tabindex="-1" aria-labelledby="record-tithe-title" aria-hidden="true"><div class="modal-dialog"><div class="modal-content">
<form method="post" action="{{ route('admin.tithing.store') }}">@csrf
<input type="hidden" name="submission_key" value="{{ old('submission_key', (string)\Illuminate\Support\Str::uuid()) }}">
<div class="modal-header"><h2 class="modal-title h5" id="record-tithe-title">Record Tithe</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
<div class="modal-body"><label class="form-label" for="tithe-amount">Amount</label><input id="tithe-amount" name="amount" type="number" min="0.01" step="0.01" required class="form-control" value="{{ old('amount',number_format($summary['balance']/100,2,'.','')) }}">
<p class="small text-muted mt-2">Available: {{ \App\Support\Money::format($summary['balance']) }}. A smaller recording leaves the remainder. An excess amount is saved as additional giving and resets outstanding to $0.</p>
<label class="form-label" for="tithe-note">Note / recipient (optional)</label><textarea class="form-control" id="tithe-note" name="note" maxlength="1000">{{ old('note') }}</textarea></div>
<div class="modal-footer"><button type="button" class="btn btn-outline-brand" data-bs-dismiss="modal">Cancel</button><button class="btn btn-brand" @disabled($summary['pending']>0)>Record Tithe</button></div></form>
</div></div></div>
@endif
</div></section>
@endsection
