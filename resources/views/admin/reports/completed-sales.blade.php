@extends('layouts.admin')
@section('title','Completed Sales '.$year.' | LandPay')
@section('body_class','admin-page')
@section('content')
<section class="admin-section report-page"><div class="container-fluid dashboard-container">
<div class="admin-heading d-flex flex-wrap justify-content-between align-items-end gap-3"><div><span class="eyebrow eyebrow-dark">Reports</span><h1>Completed Sales by Year</h1><p>Effective sale completion year: <strong>{{ $year }}</strong> • <strong>{{ $count }}</strong> completed {{ $count===1 ? 'sale' : 'sales' }}</p></div>
<div class="d-flex flex-wrap gap-2 report-actions"><a class="btn btn-outline-brand" href="{{ route('admin.reports.show') }}">All Reports</a><a class="btn btn-outline-brand" href="{{ route('admin.reports.completed-sales.export',['year'=>$year]) }}">Export CSV</a>
@if($printing)<button class="btn btn-brand" onclick="window.print()">Print report</button>@else<a class="btn btn-brand" href="{{ route('admin.reports.completed-sales',['year'=>$year,'print'=>1]) }}" target="_blank" rel="noopener">Print report</a>@endif</div></div>
@if(session('success'))<div class="alert alert-success report-actions">{{ session('success') }}</div>@endif
@if($errors->any())<div class="alert alert-danger report-actions">{{ $errors->first() }}</div>@endif
<form class="admin-next-card report-filter-card d-flex align-items-end flex-wrap gap-3 my-4"><div><label class="form-label" for="sales-year">Completion year</label><select class="form-select" name="year" id="sales-year">@foreach($years as $option)<option value="{{ $option }}" @selected($option===$year)>{{ $option }}</option>@endforeach</select></div><button class="btn btn-brand">Show year</button><span class="text-muted">Closing paperwork may still be in progress.</span></form>
@foreach(['completed'=>'Completed sales • '.$year,'deferred'=>'Deferred • date pending (all years)','review'=>'Completion date needs review (all years)','excluded'=>'Not a completed sale (all years)'] as $section=>$heading)
@if($section==='excluded' && $printing)@continue @endif
<h2 class="h4 mt-4">{{ $heading }}</h2>
@if($section==='deferred')<p class="text-muted small">Awaiting outside obligations or a known completion date. Not included in the yearly count.</p>@elseif($section==='review')<p class="text-muted small">Confirm a completion date, defer, or exclude these plans. Not included in the yearly count.</p>@endif
<div class="dashboard-table-card report-table-card table-responsive"><table class="table dashboard-table report-table align-middle mb-0">
<thead><tr><th>Client / plan</th><th>Property / APN</th><th>Plan start</th><th>Final payoff / last payment</th><th>Effective completion</th><th>Closing status</th><th>Reporting notes</th><th class="report-actions">Action</th></tr></thead><tbody>
@forelse($groups[$section] as $sale)
<tr><td>@include('admin.reports.partials.client-plan',['client'=>$sale['client'],'plan'=>$sale['plan']])</td><td>{{ $sale['plan']->title }}<small class="d-block text-muted">{{ $sale['plan']->apn ?: $sale['plan']->plan_number }}</small></td>
<td>{{ $sale['plan']->plan_start_date?->format('M j, Y') ?? '?' }}</td>
<td>{{ $sale['automatic']?->format('M j, Y') ?? 'Not established' }}<small class="d-block text-muted">Last purchase payment: {{ $sale['latestPayment']?->format('M j, Y') ?? 'Not available' }}</small></td>
<td>{{ $sale['effective']?->format('M j, Y') ?? 'Pending' }}<small class="d-block text-muted">{{ ucfirst($sale['mode']) }}</small></td>
<td>{{ $sale['plan']->closing?->label() ?? ucfirst($sale['plan']->status) }}</td>
<td>{{ $sale['issue'] }} @if($sale['balance']>0)<small class="d-block">Purchase balance {{ \App\Support\Money::format($sale['balance']) }}</small>@endif {{ $sale['decision']?->reason }}</td>
<td class="report-actions"><button class="btn btn-sm btn-outline-brand" data-bs-toggle="modal" data-bs-target="#sale-completion-{{ $sale['plan']->id }}">Adjust completion date</button></td></tr>
@empty<tr><td colspan="8" class="text-muted text-center p-4">No plans in this section.</td></tr>@endforelse
</tbody></table></div>
@if(!$printing)<div class="mt-3 report-pagination">{{ $groups[$section]->links() }}</div>
@foreach($groups[$section] as $sale)@include('admin.reports.partials.sale-completion-modal')@endforeach
@endif
@endforeach
</div></section>
@endsection
@if($printing)@push('scripts')<script>window.addEventListener('load',function(){window.print();});</script>@endpush @endif
