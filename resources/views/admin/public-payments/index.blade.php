@extends('layouts.admin')
@section('title','Public payments | LandPay')
@section('content')
<section class="admin-section"><div class="container-fluid dashboard-container"><div class="admin-heading"><h1>Public payments</h1><a href="{{route('admin.payment-methods.index')}}">Payment settings</a></div>
<div class="admin-next-card"><div class="table-responsive"><table class="table"><thead><tr><th>Date</th><th>Payer</th><th>Purpose</th><th>Total</th><th>Status</th></tr></thead><tbody>
@forelse($payments as $payment)<tr><td>{{$payment->created_at->format('M j, Y g:i A')}}</td><td><a href="{{route('admin.public-payments.show',$payment)}}">{{$payment->payer_name}}</a><br>{{$payment->payer_email}}</td><td>{{str($payment->purpose)->limit(100)}}</td><td>{{\App\Support\Money::format($payment->amount)}}</td><td>{{str($payment->status)->replace('_',' ')->title()}}</td></tr>@empty<tr><td colspan="5">No public payments yet.</td></tr>@endforelse
</tbody></table></div>{{$payments->links()}}</div></div></section>
@endsection
