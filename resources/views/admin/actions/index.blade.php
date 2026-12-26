@extends('layouts.admin')
@section('title','Admin Actions | LandPay')
@section('body_class','admin-page')
@section('content')
<section class='admin-section'><div class='container-fluid dashboard-container'>
<div class='admin-heading'><div><span class='eyebrow eyebrow-dark'>Administration</span><h1>Admin Actions</h1><p class='mb-0'>Create records, communicate with clients, and manage occasional workflows.</p></div></div>
<div class="admin-next-card mb-4" style="border-top:3px solid #c9a34b"><span class="eyebrow eyebrow-dark">Stewardship</span><h3>Tithing</h3><p><strong class="h3">{{ \App\Support\Money::format($tithing['balance']) }}</strong> available to record</p><div class="d-flex flex-wrap align-items-center gap-3 py-2">
@if($tithing['started'])<button type="button" class="btn btn-sun px-4 py-2" data-bs-toggle="modal" data-bs-target="#record-tithe">Record Tithe</button>@endif
<a class="btn btn-brand" href="{{ route('admin.tithing.index') }}">Open Tithing Ledger</a>
@if(!$tithing['started'])<small class="text-muted">Tracking has not started.</small>@endif
</div></div>
@if($tithing['started'])@include('admin.tithing.record-modal', ['summary'=>$tithing])@endif
<h2 class='h4 mt-4'>Create</h2><div class='row g-4'>
<div class='col-md-6'><div class='admin-next-card h-100'><h3>Charge Customer</h3><p>Take a card payment over the phone, apply it to a plan or invoice, and email a LandPay receipt.</p><div class="d-flex flex-wrap gap-2"><a class='btn btn-brand' href="{{route('admin.take-payment.create')}}">Charge Customer</a><a class="btn btn-outline-brand bg-white" href="{{ route('admin.public-payments.index') }}">View Public Payments</a></div></div></div>
<div class='col-md-6'><div class='admin-next-card h-100'><h3>New contract setup</h3><p>Create a client and payment plan through the guided setup.</p><a class='btn btn-brand' href={{route('admin.contract-setups.create')}}>Start contract setup</a></div></div>
<div class='col-md-6'><div class='admin-next-card h-100'><h3>Property tax invoices</h3><p>Import APNs, review matches, save drafts, and issue annual invoices.</p><a class='btn btn-brand' href={{route('admin.property-tax-batches.create')}}>Start a batch</a> <a class='btn btn-outline-brand' href={{route('admin.property-tax-batches.index')}}>View batches</a></div></div>
</div>
<h2 class='h4 mt-4'>Communicate and Coordinate</h2><div class='row g-4'>
<div class='col-md-6'><div class='admin-next-card h-100'><h3>Client banner notification</h3><p>Create an announcement for client portals.</p>
<div class="d-flex flex-wrap gap-2">
    <a class="btn btn-brand" href="{{ route('admin.announcements.create') }}">
        Create announcement
    </a>
    <a class="btn btn-outline-brand" href="{{ route('admin.announcements.index') }}">
        View announcements
    </a>
</div>
</div></div>
<div class='col-md-6'><div class='admin-next-card h-100'><h3>Secure client message</h3><p>Send a secure message to a client.</p><a class='btn btn-outline-brand' href={{route('admin.messages.create')}}>Compose message</a></div></div>
<div class='col-md-6'><div class='admin-next-card h-100'><h3>Admin Reminders</h3><p>Create and manage monthly operational reminders. {{$adminReminderCounts['due']}} due &middot; {{$adminReminderCounts['active']}} active.</p><a class='btn btn-outline-brand' href={{route('admin.reminders.index')}}>Manage reminders</a> &nbsp;&nbsp;&nbsp;  (email must be enabled in settings)</div></div>
<div class="col-md-6"><div class="admin-next-card h-100"><h3>Export for LandInvest</h3>
@if($landInvestExportEnabled)
<div class="mb-3"><span class="badge rounded-pill" style="color: #b45309; background-color: #fff7ed; border: 1px solid currentColor; white-space: normal; text-align: left; font-weight: 400; font-size: 0.9rem;">HTTPS export enabled &middot; Auto <strong>pull</strong> from LandInvest</span></div>
@endif
<p>Copy a complete CSV snapshot of plan statuses and primary client names for LandInvest.</p><a class="btn btn-outline-brand" href="{{ route('admin.landinvest.export') }}">Export for LandInvest</a></div></div>
<div class="col-md-6"><div class="admin-next-card h-100"><h3>Import from LandInvest</h3>
@if($landInvestImportEnabled)
<div class="mb-3"><span class="badge rounded-pill" style="color: #198754; background-color: #eaf6ef; border: 1px solid currentColor; white-space: normal; text-align: left; font-weight: 400; font-size: 0.9rem;">Automatic updates enabled &middot; Auto <strong>push</strong> from LandInvest</span></div>
@endif
<p>Import property repayment status from landinvest for display on dashboard and plan pages</p><a class="btn btn-outline-brand" href="{{ route('admin.landinvest.import') }}">Import from LandInvest</a></div></div>
</div>
<h2 class='h4 mt-4'>Review and maintain</h2><div class='admin-next-card'><div class='d-flex flex-wrap gap-3'>
<a href={{route('admin.property-tax-batches.index',['status'=>'draft'])}}><strong>{{$taxCounts['draft']}}</strong> draft property-tax batches</a>
<a href={{route('admin.property-tax-batches.index',['status'=>'partially_issued'])}}><strong>{{$taxCounts['partial']}}</strong> partially issued batches</a>
<a href={{route('admin.property-tax-batches.index',['email'=>'failed'])}}><strong>{{$taxCounts['failed']}}</strong> batches with failed emails</a>
</div></div>
<div class='admin-next-card mt-4'><h3>View public payments</h3><p>Review public payments, apply them to client plans, and manage refunds.</p><a class='btn btn-outline-brand' href="{{ route('admin.public-payments.index') }}">View public payments</a></div>
<div class='admin-next-card mt-4'><h3>Report snapshots</h3><p>Create and download CSV snapshots of every report, or schedule them automatically.</p><a class='btn btn-outline-brand' href={{route('admin.report-snapshots.index')}}>Manage report snapshots</a></div>
<div class="admin-next-card mt-4"><h3>Database backup</h3><p>Download the complete database structure and data as a SQL file. Database only; uploaded files are not included.</p><p class="text-muted">Creates a read-only export of the database connected to this LandPay installation. Keep the downloaded file private. Avoid running during deployments or database migrations.</p>
@error('database_backup')<div class="alert alert-danger" role="alert">{{ $message }}</div>@enderror
<form method="post" action="{{ route('admin.database-backup.download') }}">@csrf<button type="submit" class="btn btn-outline-brand">Download database backup (.sql)</button></form></div>
</div></section>
@endsection
